<?php

namespace Softlab180\Bancard\Tests\Feature;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Softlab180\Bancard\Contracts\BancardIdempotencyStore;
use Softlab180\Bancard\Contracts\Payable;
use Softlab180\Bancard\Events\PaymentFailed;
use Softlab180\Bancard\Events\PaymentSucceeded;
use Softlab180\Bancard\Exceptions\BancardChargeNotSentException;
use Softlab180\Bancard\Exceptions\BancardException;
use Softlab180\Bancard\Exceptions\BancardUnknownOutcomeException;
use Softlab180\Bancard\Models\BancardTransaction;
use Softlab180\Bancard\Models\SavedCard;
use Softlab180\Bancard\Services\BancardVPOSService;
use Softlab180\Bancard\Tests\Fixtures\TestUser;
use Softlab180\Bancard\Tests\TestCase;

/**
 * El cobro con tarjeta guardada se registra ANTES de mandarlo. Caso real (ElektroKasa, staging,
 * 2026-12-30): el aviso de Bancard llegó antes que la respuesta del cobro y se descartó como
 * "invalid token", porque el alias con que se valida se guardaba recién con la respuesta. Y si el
 * proceso moría esperando, no quedaba ningún número con qué preguntar si se cobró.
 */
class ChargePreRecordTest extends TestCase
{
    use RefreshDatabase;

    private const ALIAS = 'alias-fresco';

    private function service(): BancardVPOSService
    {
        // Mismas llaves que la config global: el webhook valida con el GlobalTenantResolver.
        return new BancardVPOSService('test_public_key', 'test_private_key', 'production');
    }

    /** Aviso de Bancard de un cobro aprobado, firmado con el alias (que no viaja en el payload). */
    private function bancardCallback(array $operation): array
    {
        $id = $operation['shop_process_id'];

        return ['operation' => [
            'token' => md5('test_private_key'.$id.'charge'.$operation['amount'].$operation['currency'].self::ALIAS),
            // Bancard lo devuelve como número JSON.
            'shop_process_id' => (int) $id,
            'response' => 'S',
            'response_code' => '00',
            'response_description' => 'Transaccion aprobada',
            'amount' => $operation['amount'],
            'currency' => $operation['currency'],
            'authorization_number' => '123456',
            'ticket_number' => '987654',
        ]];
    }

    private function approved(array $operation): array
    {
        return ['status' => 'success', 'confirmation' => [
            'shop_process_id' => $operation['shop_process_id'],
            'response' => 'S',
            'response_code' => '00',
            'authorization_number' => '123456',
            'ticket_number' => '987654',
        ]];
    }

    // -------------------------------------------- el aviso llega antes que la respuesta

    public function test_un_aviso_que_llega_antes_que_la_respuesta_se_valida_y_se_procesa(): void
    {
        $this->assertEarlyCallbackIsProcessed(persist: true);
    }

    public function test_un_aviso_temprano_se_procesa_tambien_sin_bancard_transactions(): void
    {
        $this->assertEarlyCallbackIsProcessed(persist: false);
    }

    private function assertEarlyCallbackIsProcessed(bool $persist): void
    {
        config(['bancard.persist_transactions' => $persist]);
        Event::fake([PaymentSucceeded::class]);
        Http::fake(function ($request) {
            $operation = $request->data()['operation'];
            $this->postJson('/webhooks/bancard/confirmation', $this->bancardCallback($operation))
                ->assertOk()->assertExactJson(['status' => 'success']);

            return Http::response($this->approved($operation));
        });

        $result = $this->service()->chargeWithToken($this->payable(), self::ALIAS);

        $this->assertTrue($result['payment_completed']);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Event::assertDispatched(PaymentSucceeded::class, fn ($e) => $e->shopProcessId === $result['shop_process_id']);
    }

    public function test_la_respuesta_no_vuelve_a_pendiente_lo_que_el_aviso_ya_marco_pagado(): void
    {
        config(['bancard.persist_transactions' => true]);
        Http::fake(function ($request) {
            $operation = $request->data()['operation'];
            $this->postJson('/webhooks/bancard/confirmation', $this->bancardCallback($operation))->assertOk();

            return Http::response($this->approved($operation));
        });

        $result = $this->service()->chargeWithToken($this->payable(), self::ALIAS);

        $tx = BancardTransaction::where('shop_process_id', $result['shop_process_id'])->sole();
        $this->assertSame('paid', $tx->status);
        $this->assertSame('123456', $tx->authorization_number);
        $this->assertNotNull($tx->processed_at);
    }

    public function test_un_timeout_no_vuelve_a_pendiente_lo_que_el_aviso_ya_marco_pagado(): void
    {
        config(['bancard.persist_transactions' => true]);
        Http::fake(function ($request) {
            $this->postJson('/webhooks/bancard/confirmation', $this->bancardCallback($request->data()['operation']))->assertOk();

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        try {
            $this->service()->chargeWithToken($this->payable(), self::ALIAS);
            $this->fail('Debió lanzar BancardUnknownOutcomeException');
        } catch (BancardUnknownOutcomeException $e) {
            $this->assertSame('paid', BancardTransaction::where('shop_process_id', $e->shopProcessId)->sole()->status);
        }
    }

    public function test_un_aviso_temprano_no_se_pisa_al_guardar_el_process_id(): void
    {
        // Respuesta con process_id Y resultado: el aviso ya cerró la transacción.
        config(['bancard.persist_transactions' => true]);
        Http::fake(function ($request) {
            $operation = $request->data()['operation'];
            $this->postJson('/webhooks/bancard/confirmation', $this->bancardCallback($operation))->assertOk();
            $response = $this->approved($operation);
            $response['confirmation']['process_id'] = 'proc-1';

            return Http::response($response);
        });
        $payable = $this->payable();

        $result = $this->service()->chargeWithToken($payable, self::ALIAS);

        $tx = BancardTransaction::where('shop_process_id', $result['shop_process_id'])->sole();
        $this->assertSame(['paid', 'proc-1'], [$tx->status, $tx->process_id]);
        // Sin desafío pendiente no hay segundo aviso: podría pisar lo que el evento ya acreditó.
        $this->assertCount(1, $payable->calls);
    }

    public function test_requery_sin_resultado_no_da_por_fallido_un_cobro_en_camino(): void
    {
        config(['bancard.webhook_verification' => 'requery']);
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);
        Http::fake(['*/single_buy/confirmations' => Http::response(['status' => 'success'])]);

        $this->postJson('/webhooks/bancard/confirmation', ['operation' => ['shop_process_id' => 123456789012345]])
            ->assertOk()->assertExactJson(['status' => 'success']);

        Event::assertNothingDispatched();
    }

    // --------------------------------------------------- el proceso muere en el medio

    public function test_al_salir_el_cobro_ya_esta_todo_guardado(): void
    {
        // Lo que se ve desde adentro del pedido HTTP es lo que quedaría si el proceso muere ahí.
        config(['bancard.persist_transactions' => true]);
        $payable = $this->payable();
        $payable->id = '0f8fad5b-d9cb-469f-a165-70867728950e';
        $seen = null;
        Http::fake(function ($request) use ($payable, &$seen) {
            $operation = $request->data()['operation'];
            $id = $operation['shop_process_id'];
            $seen = [
                'id' => $id,
                'alias' => app(BancardIdempotencyStore::class)->aliasTokenFor($id),
                'tx' => BancardTransaction::where('shop_process_id', $id)->first()?->only(['type', 'status', 'amount', 'currency', 'alias_token', 'payable_id']),
                'payable' => $payable->calls,
            ];

            return Http::response($this->approved($operation));
        });

        $result = $this->service()->chargeWithToken($payable, self::ALIAS);

        $this->assertSame($result['shop_process_id'], $seen['id']);
        $this->assertSame(self::ALIAS, $seen['alias']);
        $this->assertSame([
            'type' => 'charge', 'status' => 'pending', 'amount' => '114900.00', 'currency' => 'PYG',
            'alias_token' => self::ALIAS, 'payable_id' => $payable->id,
        ], $seen['tx']);
        $this->assertSame([[
            'shop_process_id' => $seen['id'], 'process_id' => null, 'amount' => '114900.00', 'currency' => 'PYG',
        ]], $seen['payable']);
    }

    // ------------------------------------------------------------- storeBancardPayment

    public function test_sin_3ds_store_bancard_payment_se_llama_una_sola_vez(): void
    {
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));
        $payable = $this->payable();

        $this->service()->chargeWithToken($payable, self::ALIAS);

        $this->assertCount(1, $payable->calls);
    }

    public function test_con_resultado_desconocido_store_bancard_payment_se_llama_una_sola_vez(): void
    {
        Http::fake(['*' => Http::response('', 502)]);
        $payable = $this->payable();

        try {
            $this->service()->chargeWithToken($payable, self::ALIAS);
            $this->fail('Debió lanzar BancardUnknownOutcomeException');
        } catch (BancardUnknownOutcomeException $e) {
            $this->assertCount(1, $payable->calls);
            $this->assertSame($e->shopProcessId, $payable->calls[0]['shop_process_id']);
        }
    }

    public function test_con_3ds_se_avisa_de_nuevo_con_el_process_id(): void
    {
        config(['bancard.persist_transactions' => true]);
        Http::fake(['*' => Http::response(['status' => 'success', 'confirmation' => ['process_id' => 'proc-3ds']])]);
        $payable = $this->payable();

        $result = $this->service()->chargeWithToken($payable, self::ALIAS);

        $this->assertTrue($result['requires_3ds']);
        $this->assertSame([null, 'proc-3ds'], array_column($payable->calls, 'process_id'));
        $this->assertCount(1, array_unique(array_column($payable->calls, 'shop_process_id')));
        $tx = BancardTransaction::where('shop_process_id', $result['shop_process_id'])->sole();
        $this->assertSame('proc-3ds', $tx->process_id);
        $this->assertSame('pending', $tx->status);
    }

    public function test_si_el_segundo_aviso_falla_el_cobro_sigue_devolviendo_su_resultado(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'confirmation' => ['process_id' => 'proc-3ds']])]);
        $payable = $this->payable(failWhen: fn (array $data) => $data['process_id'] !== null);

        $this->assertTrue($this->service()->chargeWithToken($payable, self::ALIAS)['requires_3ds']);
    }

    public function test_si_no_se_puede_guardar_el_process_id_igual_devuelve_el_3ds(): void
    {
        config(['bancard.persist_transactions' => true]);
        Http::fake(function () {
            Schema::drop('bancard_transactions');

            return Http::response(['status' => 'success', 'confirmation' => ['process_id' => 'proc-3ds']]);
        });

        $this->assertSame('proc-3ds', $this->service()->chargeWithToken($this->payable(), self::ALIAS)['process_id']);
    }

    // --------------------------------------- ids que la columna payable_id no acepta

    public function test_un_id_que_no_entra_en_payable_id_no_impide_cobrar_y_el_numero_queda(): void
    {
        // En PostgreSQL payable_id es uuid: un id entero o "tenant_1_plan_2" no entra. Antes se
        // logueaba y se cobraba sin registro. El enlace se pierde; el número, no.
        config(['bancard.persist_transactions' => true]);
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER solo_uuid BEFORE INSERT ON bancard_transactions
                WHEN NEW.payable_id IS NOT NULL AND length(NEW.payable_id) <> 36
                BEGIN SELECT RAISE(ABORT, 'invalid input syntax for type uuid'); END");
        }
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));

        $result = $this->service()->chargeWithToken($this->payable(), self::ALIAS);

        $this->assertTrue($result['payment_completed']);
        $tx = BancardTransaction::where('shop_process_id', $result['shop_process_id'])->sole();
        $this->assertSame(['pending', self::ALIAS, null], [$tx->status, $tx->alias_token, $tx->payable_id]);
    }

    // -------------------------------------------- si no se puede registrar, no se cobra

    private function assertNotSent(callable $charge): BancardChargeNotSentException
    {
        Http::fake();

        try {
            $charge();
            $this->fail('Debió lanzar BancardChargeNotSentException');
        } catch (BancardChargeNotSentException $e) {
            Http::assertNothingSent();
            $this->assertInstanceOf(BancardException::class, $e);
            $this->assertNotInstanceOf(BancardUnknownOutcomeException::class, $e);
            $this->assertNotSame('', $e->shopProcessId);

            return $e;
        }
    }

    public function test_si_el_alias_no_queda_guardado_no_se_cobra(): void
    {
        // El store por defecto no lanza (loguea): se comprueba leyéndolo.
        config(['bancard.persist_transactions' => false]);
        Schema::drop('bancard_processed_callbacks');

        $this->assertNotSent(fn () => $this->service()->chargeWithToken($this->payable(), self::ALIAS));
    }

    public function test_en_modo_requery_el_alias_no_hace_falta(): void
    {
        config(['bancard.persist_transactions' => false, 'bancard.webhook_verification' => 'requery']);
        Schema::drop('bancard_processed_callbacks');
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));

        $this->assertTrue($this->service()->chargeWithToken($this->payable(), self::ALIAS)['payment_completed']);
    }

    public function test_si_el_store_devuelve_otro_alias_no_se_cobra(): void
    {
        $this->app->instance(BancardIdempotencyStore::class, $this->store(alias: 'otro'));

        $this->assertNotSent(fn () => $this->service()->chargeWithToken($this->payable(), self::ALIAS));
    }

    public function test_en_modo_requery_un_store_que_lanza_no_frena_el_cobro(): void
    {
        config(['bancard.webhook_verification' => 'requery']);
        $this->app->instance(BancardIdempotencyStore::class, $this->store(throws: true));
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));

        $this->assertTrue($this->service()->chargeWithToken($this->payable(), self::ALIAS)['payment_completed']);
    }

    /** Los mensajes de la excepción y de todas sus causas: lo que escribe report($e). */
    private function chain(?\Throwable $e): string
    {
        return $e === null ? '' : $e->getMessage()."\n".$this->chain($e->getPrevious());
    }

    public function test_la_causa_encadenada_no_lleva_el_sql_ni_el_alias(): void
    {
        // Quien haga report($e) escribe en su log la cadena entera de excepciones.
        config(['bancard.persist_transactions' => true]);
        Schema::table('bancard_transactions', fn ($table) => $table->dropColumn('alias_token'));

        $e = $this->assertNotSent(fn () => $this->service()->chargeWithToken($this->payable(), self::ALIAS));

        $this->assertStringContainsString('SQLSTATE', $e->getPrevious()->getMessage());
        $this->assertStringNotContainsString(self::ALIAS, $this->chain($e));
        $this->assertStringNotContainsStringIgnoringCase('insert into', $this->chain($e));
    }

    public function test_un_bloqueo_o_un_error_de_base_envuelto_tampoco_muestra_el_alias(): void
    {
        // Dentro de otra transacción, Laravel relanza el bloqueo como DeadlockException: no es una
        // QueryException, pero copia su mensaje con el SQL.
        config(['bancard.webhook.log_payloads' => false]); // el log de pedidos es otro camino
        $pdo = new \PDOException('deadlock detected');
        $query = new QueryException('testing', 'insert into t (alias_token) values (?)', [self::ALIAS], $pdo);
        $this->assertStringContainsString(self::ALIAS, $query->getMessage());

        foreach ([
            new DeadlockException($query->getMessage(), 0, $query),
            new \RuntimeException('Falló: '.$query->getMessage(), 0, $query),
        ] as $boom) {
            $logged = '';
            Log::listen(function ($message) use (&$logged) {
                $logged .= $message->message.json_encode($message->context);
            });

            $e = $this->assertNotSent(fn () => $this->service()->chargeWithToken(
                $this->payable(), self::ALIAS, beforeSend: fn () => throw $boom
            ));

            $this->assertStringContainsString('error de base de datos', $logged);
            $this->assertStringNotContainsString(self::ALIAS, $logged);
            $this->assertStringNotContainsString(self::ALIAS, $this->chain($e));
        }
    }

    public function test_ni_el_mensaje_ni_el_log_muestran_el_sql_ni_el_alias(): void
    {
        config(['bancard.persist_transactions' => true]);
        Schema::table('bancard_transactions', fn ($table) => $table->dropColumn('alias_token'));
        $logged = '';
        Log::listen(function ($message) use (&$logged) {
            $logged .= $message->message.json_encode($message->context);
        });

        $e = $this->assertNotSent(fn () => $this->service()->chargeWithToken($this->payable(), self::ALIAS));

        foreach ([$e->getMessage(), $logged] as $text) {
            $this->assertStringContainsString('no se pudo registrar', $text);
            $this->assertStringNotContainsStringIgnoringCase('insert into', $text);
        }
        $this->assertStringNotContainsString(self::ALIAS, $e->getMessage());
        $this->assertNotNull($e->getPrevious());
    }

    public function test_una_fila_guardada_que_igual_lanza_no_queda_pendiente(): void
    {
        config(['bancard.persist_transactions' => true]);
        BancardTransaction::created(fn () => throw new \RuntimeException('observer'));

        try {
            $e = $this->assertNotSent(fn () => $this->service()->chargeWithToken($this->payable(), self::ALIAS));
        } finally {
            BancardTransaction::flushEventListeners();
        }

        $this->assertFalse(BancardTransaction::where('shop_process_id', $e->shopProcessId)->where('status', 'pending')->exists());
    }

    public function test_cobrar_dentro_de_una_transaccion_deja_un_aviso_en_el_log(): void
    {
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));
        $warnings = [];
        Log::listen(function ($message) use (&$warnings) {
            if ($message->level === 'warning') {
                $warnings[] = $message->message;
            }
        });

        DB::transaction(fn () => $this->service()->chargeWithToken($this->payable(), self::ALIAS));

        $this->assertStringContainsString('dentro de una transacción', implode("\n", $warnings));
    }

    public function test_el_alias_se_lee_de_la_conexion_de_escritura(): void
    {
        // Réplica atrasada: la lectura va a una base que todavía no tiene el alias.
        $files = array_map(fn () => tempnam(sys_get_temp_dir(), 'bancard'), [0, 1]);
        try {
            foreach ($files as $file) {
                config(['database.connections.tmp' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
                DB::purge('tmp');
                $this->artisan('migrate', ['--database' => 'tmp'])->run();
            }
            DB::purge('tmp');
            config([
                'database.connections.tmp' => ['driver' => 'sqlite', 'prefix' => '', 'read' => ['database' => $files[0]], 'write' => ['database' => $files[1]]],
                'database.default' => 'tmp',
                'bancard.persist_transactions' => false,
            ]);
            Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));

            $this->assertTrue($this->service()->chargeWithToken($this->payable(), self::ALIAS)['payment_completed']);
        } finally {
            config(['database.default' => 'testing']);
            DB::purge('tmp');
            array_map('unlink', $files);
        }
    }

    public function test_si_la_transaccion_no_queda_guardada_no_se_cobra(): void
    {
        config(['bancard.persist_transactions' => true]);
        Schema::drop('bancard_transactions');
        $payable = $this->payable();

        $this->assertNotSent(fn () => $this->service()->chargeWithToken($payable, self::ALIAS));
        $this->assertSame([], $payable->calls, 'La tienda no se entera de un cobro que no pudo ni registrarse');
    }

    public function test_sin_persistencia_la_tabla_de_transacciones_no_hace_falta(): void
    {
        config(['bancard.persist_transactions' => false]);
        Schema::drop('bancard_transactions');
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));

        $this->assertTrue($this->service()->chargeWithToken($this->payable(), self::ALIAS)['payment_completed']);
    }

    public function test_si_store_bancard_payment_falla_no_se_cobra_y_no_queda_pendiente(): void
    {
        config(['bancard.persist_transactions' => true]);
        $boom = new \RuntimeException('DB de la tienda caída');
        $payable = $this->payable(failWhen: fn () => throw $boom);

        $e = $this->assertNotSent(fn () => $this->service()->chargeWithToken($payable, self::ALIAS));

        $this->assertSame($boom, $e->getPrevious());
        // Nunca salió: si quedara 'pending', la tienda la vería como un cobro en curso.
        $tx = BancardTransaction::where('shop_process_id', $e->shopProcessId)->sole();
        $this->assertSame('failed', $tx->status);
        $this->assertNotNull($tx->processed_at);
    }

    // -------------------------------------------------------------------- beforeSend

    public function test_before_send_recibe_el_numero_antes_de_mandar_el_cobro(): void
    {
        $order = [];
        Http::fake(function ($request) use (&$order) {
            $order[] = 'http:'.$request->data()['operation']['shop_process_id'];

            return Http::response($this->approved($request->data()['operation']));
        });

        $result = $this->service()->chargeWithToken($this->payable(), self::ALIAS, beforeSend: function (string $id) use (&$order) {
            $order[] = 'before:'.$id;
        });

        $id = $result['shop_process_id'];
        $this->assertSame(["before:$id", "http:$id"], $order);
    }

    public function test_before_send_va_antes_que_store_bancard_payment(): void
    {
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));
        $payable = $this->payable();
        $callsAtBeforeSend = null;

        $this->service()->chargeWithToken($payable, self::ALIAS, beforeSend: function () use ($payable, &$callsAtBeforeSend) {
            $callsAtBeforeSend = count($payable->calls);
        });

        $this->assertSame(0, $callsAtBeforeSend);
    }

    public function test_si_before_send_lanza_no_se_cobra(): void
    {
        config(['bancard.persist_transactions' => true]);
        $boom = new \RuntimeException('no pude guardar');

        $e = $this->assertNotSent(fn () => $this->service()->chargeWithToken(
            $this->payable(), self::ALIAS, beforeSend: fn () => throw $boom,
        ));

        $this->assertSame($boom, $e->getPrevious());
        $this->assertSame('failed', BancardTransaction::where('shop_process_id', $e->shopProcessId)->sole()->status);
    }

    public function test_el_trait_pasa_before_send(): void
    {
        Http::fake([
            '*/users/*/cards' => Http::response(['status' => 'success', 'cards' => [
                ['card_id' => 7, 'alias_token' => self::ALIAS, 'card_masked_number' => '4111********1111', 'expiration_date' => '12/40'],
            ]]),
            '*/charge' => fn ($request) => Http::response($this->approved($request->data()['operation'])),
        ]);
        SavedCard::create([
            'user_type' => 'test-user', 'user_id' => 1, 'alias_token' => 'viejo', 'card_id' => 7,
            'card_masked_number' => '4111********1111', 'expiration_date' => '12/40', 'is_default' => true,
        ]);
        $ids = [];

        $result = (new TestUser())->chargeDefaultCard($this->payable(), beforeSend: function (string $id) use (&$ids) {
            $ids[] = $id;
        });

        $this->assertSame([$result['shop_process_id']], $ids);
    }

    // -------------------------------------------------- compatibilidad con los parches

    public function test_un_consumidor_que_reemplaza_generate_shop_process_id_sigue_funcionando(): void
    {
        // PropioShop y ElektroKasa: enganchan el número acá; su excepción sale tal cual.
        $boom = new \DomainException('no guardé el número');
        $service = new class('test_public_key', 'test_private_key', 'production') extends BancardVPOSService
        {
            public ?\Closure $hook = null;

            protected function generateShopProcessId(): string
            {
                $id = parent::generateShopProcessId();
                ($this->hook)($id);

                return $id;
            }
        };
        Http::fake(fn ($request) => Http::response($this->approved($request->data()['operation'])));

        $ids = [];
        $service->hook = function (string $id) use (&$ids) { $ids[] = $id; };
        $result = $service->chargeWithToken($this->payable(), self::ALIAS);
        $this->assertSame([$result['shop_process_id']], $ids);

        $service->hook = fn () => throw $boom;
        $this->expectExceptionObject($boom);
        $service->chargeWithToken($this->payable(), self::ALIAS);
    }

    // ------------------------------------------------------------------------ helpers

    private function store(string $alias = '', bool $throws = false): BancardIdempotencyStore
    {
        return new class($alias, $throws) implements BancardIdempotencyStore
        {
            public function __construct(private string $alias, private bool $throws) {}

            public function claim(string $shopProcessId): bool { return true; }
            public function rememberAliasToken(string $shopProcessId, string $aliasToken): void
            {
                if ($this->throws) {
                    throw new \RuntimeException('redis caído');
                }
            }
            public function aliasTokenFor(string $shopProcessId): ?string { return $this->alias; }
        };
    }

    private function payable(?\Closure $failWhen = null): Payable
    {
        return new class($failWhen) implements Payable
        {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public int|string $id = 'tenant_1_plan_2';

            public function __construct(private ?\Closure $failWhen) {}

            public function getPayableId(): int|string { return $this->id; }
            public function getPayableAmount(): float|int { return 114900; }
            public function getPayableCurrency(): string { return 'PYG'; }
            public function getPayableDescription(): string { return 'Orden de prueba'; }
            public function storeBancardPayment(array $paymentData): void
            {
                if ($this->failWhen && ($this->failWhen)($paymentData)) {
                    throw new \RuntimeException('storeBancardPayment falló');
                }
                $this->calls[] = $paymentData;
            }
            public function markAsPaid(array $confirmationData): void {}
            public function markAsFailed(array $errorData): void {}
        };
    }
}
