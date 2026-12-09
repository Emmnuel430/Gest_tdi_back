<?php

namespace Tests\Feature;

use App\Mail\AdminManualPaymentNotification;
use App\Mail\InstallmentPaidMail;
use App\Mail\OrderConfirm;
use App\Mail\PrayerRequestValidated;
use App\Mail\SubscriptionWelcomeMail;
use App\Mail\TsedakaThankYou;
use App\Models\Adherent;
use App\Models\Order;
use App\Models\Page;
use App\Models\PrayerRequest;
use App\Models\Section;
use App\Models\SubscriptionPlan;
use App\Models\Subsection;
use App\Models\Transaction;
use App\Models\Tsedaka;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManualMobileMoneyPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.payment.driver' => 'manual',
            'mail.from.address' => 'contact@torahdiffusion.ci',
            'mail.from.name' => 'Torah Diffusion Internationale',
        ]);
    }

    private function createSuperAdmin(): User
    {
        return User::create([
            'name' => 'Admin TDI',
            'pseudo' => 'admin_tdi_'.uniqid(),
            'password' => Hash::make('password123'),
            'role' => 'super_admin',
        ]);
    }

    public function test_manual_initiate_does_not_call_paystack_and_returns_mobile_money_operators()
    {
        Http::fake();

        $page = Page::create(['title' => 'Bibliothèque', 'slug' => 'bibliotheque', 'template' => 'boutique']);
        $section = Section::create(['page_id' => $page->id, 'title' => 'Ouvrages', 'order' => 1]);
        $book = Subsection::create([
            'section_id' => $section->id,
            'title' => 'Guide de Prière PDF',
            'type' => 'ressource',
            'prix' => 5000,
            'link' => 'https://drive.torahdiffusion.ci/guide.pdf',
            'order' => 1,
        ]);

        // Montant falsifié rejeté même en mode manuel
        $this->postJson('/api/payments/initiate', [
            'nom' => 'Lévi',
            'email' => 'levi@example.com',
            'numero' => '0701020304',
            'type' => 'cart',
            'totalPrice' => 500,
            'cart' => [['product_id' => $book->id, 'quantity' => 2]],
        ])->assertStatus(422);

        // Initiation valide
        $res = $this->postJson('/api/payments/initiate', [
            'nom' => 'Lévi',
            'email' => 'levi@example.com',
            'numero' => '0701020304',
            'type' => 'cart',
            'totalPrice' => 10000,
            'cart' => [['product_id' => $book->id, 'quantity' => 2]],
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('mode', 'manual')
            ->assertJsonPath('amount', 10000)
            ->assertJsonPath('currency', 'XOF');

        $this->assertStringStartsWith('TDI-', $res->json('reference'));
        $this->assertCount(3, $res->json('operators'));
        Http::assertNothingSent();
    }

    public function test_library_resource_manual_flow_notifies_admin_then_sends_resource_only_after_backoffice_confirmation()
    {
        Mail::fake();

        $page = Page::create(['title' => 'Bibliothèque', 'slug' => 'bibliotheque', 'template' => 'boutique']);
        $section = Section::create(['page_id' => $page->id, 'title' => 'Livres PDF', 'order' => 1]);
        $book = Subsection::create([
            'section_id' => $section->id,
            'title' => 'Sefer Tehilim Numérique',
            'type' => 'ressource',
            'prix' => 4000,
            'link' => 'https://drive.torahdiffusion.ci/tehilim.pdf',
            'order' => 1,
        ]);

        $initRes = $this->postJson('/api/payments/initiate', [
            'nom' => 'Sarah',
            'email' => 'sarah@example.com',
            'numero' => '0708091011',
            'type' => 'cart',
            'totalPrice' => 4000,
            'cart' => [['product_id' => $book->id, 'quantity' => 1, 'itemFrom' => 'bibliotheque']],
        ])->assertStatus(200);

        $reference = $initRes->json('reference');

        // Étape 2 : Client clique "J'ai effectué le paiement"
        $confirmRes = $this->postJson('/api/payments/confirm-manual', [
            'reference' => $reference,
            'operator' => 'wave',
            'payer_phone' => '0502001122',
            'operator_reference' => 'WAVE-TX-9988',
            'nom' => 'Sarah',
            'email' => 'sarah@example.com',
            'numero' => '0708091011',
            'type' => 'cart',
            'totalPrice' => 4000,
            'totalItems' => 1,
            'cart' => [['product_id' => $book->id, 'quantity' => 1, 'itemFrom' => 'bibliotheque']],
        ]);

        $confirmRes->assertStatus(201)
            ->assertJsonPath('status', 'pending_validation');

        // Anti-doublon idempotent
        $this->postJson('/api/payments/confirm-manual', [
            'reference' => $reference,
            'operator' => 'wave',
            'payer_phone' => '0502001122',
            'nom' => 'Sarah',
            'email' => 'sarah@example.com',
            'numero' => '0708091011',
            'type' => 'cart',
            'totalPrice' => 4000,
            'cart' => [['product_id' => $book->id, 'quantity' => 1]],
        ])->assertStatus(200)->assertJsonPath('status', 'already_declared');

        $order = Order::where('reference', $reference)->firstOrFail();
        $transaction = Transaction::where('reference', $reference)->firstOrFail();

        $this->assertEquals('pending', $transaction->status);
        $this->assertEquals('pending', $order->resource_delivery_status);

        // Le mail d'alerte admin est bien envoyé à MAIL_FROM_ADDRESS, mais AUCUNE ressource n'est envoyée au client avant validation !
        Mail::assertSent(AdminManualPaymentNotification::class, function ($mail) {
            return $mail->hasTo('contact@torahdiffusion.ci');
        });
        Mail::assertNotSent(OrderConfirm::class);

        // Les revenus validés ne doivent pas inclure les transactions en attente
        Sanctum::actingAs($this->createSuperAdmin());
        $statsBefore = $this->getJson('/api/transactions/stats')->assertStatus(200);
        $this->assertEquals(0, (float) $statsBefore->json('total_revenue'));

        // Étape 3 : L'administrateur valide le paiement depuis Commandes
        $validateRes = $this->postJson("/api/orders/{$order->id}/confirm-payment");
        $validateRes->assertStatus(200)->assertJsonPath('success', true);

        $this->assertEquals('success', $transaction->fresh()->status);
        $this->assertEquals('sent', $order->fresh()->resource_delivery_status);

        Mail::assertSent(OrderConfirm::class, function ($mail) {
            return $mail->hasTo('sarah@example.com')
                && count($mail->resources) === 1
                && $mail->resources[0]['link'] === 'https://drive.torahdiffusion.ci/tehilim.pdf';
        });

        $statsAfter = $this->getJson('/api/transactions/stats')->assertStatus(200);
        $this->assertEquals(4000, (float) $statsAfter->json('total_revenue'));
    }

    public function test_tsedaka_manual_flow_and_manual_confirmation_mail_trigger()
    {
        Mail::fake();

        $confirmRes = $this->postJson('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-DON001',
            'operator' => 'orange_money',
            'payer_phone' => '0705112233',
            'nom' => 'Moché',
            'prenom' => 'Ben',
            'email' => 'moche@example.com',
            'numero' => '0705112233',
            'montant' => 5000,
            'totalPrice' => 5000,
            'anonymous' => false,
            'message' => 'Pour le soutien de la communauté',
            'type' => 'tsedaka',
        ])->assertStatus(201);

        $tsedaka = Tsedaka::where('reference', 'TDI-20261209-DON001')->firstOrFail();
        $this->assertEquals('pending', $tsedaka->transaction->status);

        Mail::assertSent(AdminManualPaymentNotification::class, fn ($m) => $m->hasTo('contact@torahdiffusion.ci'));
        Mail::assertNotSent(TsedakaThankYou::class);

        Sanctum::actingAs($this->createSuperAdmin());

        // Validation depuis l'onglet Tsedakas
        $this->postJson("/api/tsedakas/{$tsedaka->id}/confirm")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertEquals('success', $tsedaka->fresh()->transaction->status);
        Mail::assertSent(TsedakaThankYou::class, fn ($m) => $m->hasTo('moche@example.com'));

        // Renvoi manuel vers une adresse corrigée
        $this->postJson("/api/tsedakas/{$tsedaka->id}/send-confirmation", [
            'email' => 'moche.alt@example.com',
        ])->assertStatus(200);

        Mail::assertSent(TsedakaThankYou::class, fn ($m) => $m->hasTo('moche.alt@example.com'));
    }

    public function test_prayer_request_manual_flow_with_bundled_tsedaka_and_validation()
    {
        Mail::fake();

        $this->postJson('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-PRI001',
            'operator' => 'mtn_momo',
            'payer_phone' => '0504009988',
            'nom' => 'Esther',
            'prenom' => 'Malka',
            'email' => 'esther@example.com',
            'numero' => '0504009988',
            'objet' => 'Refoua Chelema',
            'message' => 'Prière de guérison',
            'montant' => 3000,
            'montant_tsedaka' => 2000,
            'totalPrice' => 5000,
            'type' => 'prayer-request',
        ])->assertStatus(201);

        $prayer = PrayerRequest::where('email', 'esther@example.com')->firstOrFail();
        $this->assertFalse((bool) $prayer->is_validated);
        Mail::assertNotSent(PrayerRequestValidated::class);

        Sanctum::actingAs($this->createSuperAdmin());

        $this->postJson("/api/prayer-requests/{$prayer->id}/validate")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertTrue((bool) $prayer->fresh()->is_validated);
        $this->assertEquals('success', $prayer->transactions()->first()->status);
        $this->assertDatabaseHas('tsedakas', [
            'reference' => 'TDI-20261209-PRI001-TSEDAKA',
            'montant' => 2000,
        ]);

        Mail::assertSent(PrayerRequestValidated::class, fn ($m) => $m->hasTo('esther@example.com'));
    }

    public function test_subscription_registration_and_student_installment_manual_flows_without_password_leak()
    {
        Mail::fake();

        $studentPlan = SubscriptionPlan::create([
            'name' => 'Étudiant Akadem',
            'billing_type' => 'hybrid',
            'is_student_plan' => true,
            'registration_fee' => 10000,
            'monthly_price' => 5000,
            'total_payments' => 3,
            'duration_months' => 4,
        ]);

        // 1. Inscription initiale
        $init = $this->postJson('/api/payments/initiate', [
            'nom' => 'Azoulay',
            'prenom' => 'Yoni',
            'email' => 'yoni@example.com',
            'numero' => '0707070707',
            'password' => 'TorahPass2026!',
            'subscription_plan_id' => $studentPlan->id,
            'payment_step' => 'registration',
            'type' => 'subscription',
            'totalPrice' => 10000,
        ])->assertStatus(200);

        $regRef = $init->json('reference');

        $this->postJson('/api/payments/confirm-manual', [
            'reference' => $regRef,
            'operator' => 'wave',
            'payer_phone' => '0502778899',
            'nom' => 'Azoulay',
            'prenom' => 'Yoni',
            'email' => 'yoni@example.com',
            'numero' => '0707070707',
            'password' => 'TorahPass2026!',
            'subscription_plan_id' => $studentPlan->id,
            'payment_step' => 'registration',
            'type' => 'subscription',
            'totalPrice' => 10000,
        ])->assertStatus(201);

        $regTx = Transaction::where('reference', $regRef)->firstOrFail();
        $adherent = Adherent::where('email', 'yoni@example.com')->firstOrFail();

        // Sécurité : mot de passe absent de metadata et connexion bloquée tant que non validé
        $this->assertArrayNotHasKey('password', $regTx->metadata ?? []);
        $this->assertFalse((bool) $adherent->is_active);
        $this->postJson('/api/adherent/login', [
            'email' => 'yoni@example.com',
            'password' => 'TorahPass2026!',
        ])->assertStatus(403);

        // Validation admin depuis Adhérents
        Sanctum::actingAs($this->createSuperAdmin());
        $this->postJson("/api/adherents/{$adherent->id}/confirm-payment")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $adherent->refresh();
        $this->assertTrue((bool) $adherent->is_active);
        $this->assertNotNull($adherent->activeSubscription);
        $this->assertEquals(3, $adherent->activeSubscription->remaining_months);
        Mail::assertSent(SubscriptionWelcomeMail::class, fn ($m) => $m->hasTo('yoni@example.com'));

        // L'adhérent peut désormais se connecter avec son mot de passe choisi
        $this->postJson('/api/adherent/login', [
            'email' => 'yoni@example.com',
            'password' => 'TorahPass2026!',
        ])->assertStatus(200);

        // 2. Paiement d'une mensualité étudiante depuis l'espace adhérent
        $this->postJson('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-MENS01',
            'operator' => 'orange_money',
            'payer_phone' => '0707070707',
            'nom' => 'Azoulay',
            'prenom' => 'Yoni',
            'email' => 'yoni@example.com',
            'numero' => '0707070707',
            'password' => 'null',
            'subscription_plan_id' => $studentPlan->id,
            'payment_step' => 'installment',
            'type' => 'subscription',
            'totalPrice' => 5000,
        ])->assertStatus(201);

        // Avant validation admin, remaining_months reste à 3
        $this->assertEquals(3, $adherent->activeSubscription->fresh()->remaining_months);

        $instTx = Transaction::where('reference', 'TDI-20261209-MENS01')->firstOrFail();

        // Validation depuis l'onglet global Transactions
        $this->patchJson("/api/transactions/{$instTx->id}/status", [
            'status' => 'success',
        ])->assertStatus(200);

        $this->assertEquals(2, $adherent->activeSubscription->fresh()->remaining_months);
        Mail::assertSent(InstallmentPaidMail::class, fn ($m) => $m->hasTo('yoni@example.com'));
    }
}
