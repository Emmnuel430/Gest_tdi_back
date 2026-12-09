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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManualMobileMoneyPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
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

    private function fakeProof(string $name = 'capture-depot.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 600, 900);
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

        $this->postJson('/api/payments/initiate', [
            'nom' => 'Lévi',
            'email' => 'levi@example.com',
            'numero' => '0701020304',
            'type' => 'cart',
            'totalPrice' => 500,
            'cart' => [['product_id' => $book->id, 'quantity' => 2]],
        ])->assertStatus(422);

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

    public function test_confirm_manual_requires_deposit_screenshot_proof()
    {
        $this->postJson('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-NOPROOF',
            'payer_phone' => '0705112233',
            'nom' => 'Moché',
            'prenom' => 'Ben',
            'email' => 'moche@example.com',
            'numero' => '0705112233',
            'montant' => 5000,
            'totalPrice' => 5000,
            'anonymous' => false,
            'type' => 'tsedaka',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['proof']);
    }

    public function test_library_resource_and_boutique_only_orders_set_proper_resource_delivery_status()
    {
        Mail::fake();

        $page = Page::create(['title' => 'Catalogue', 'slug' => 'boutique', 'template' => 'boutique']);
        $section = Section::create(['page_id' => $page->id, 'title' => 'Articles', 'order' => 1]);
        $book = Subsection::create([
            'section_id' => $section->id,
            'title' => 'Sefer Tehilim Numérique',
            'type' => 'ressource',
            'prix' => 4000,
            'link' => 'https://drive.torahdiffusion.ci/tehilim.pdf',
            'order' => 1,
        ]);
        $physicalProduct = Subsection::create([
            'section_id' => $section->id,
            'title' => 'Kippa Brodée',
            'type' => 'produit',
            'prix' => 3000,
            'link' => null,
            'order' => 2,
        ]);

        // 1. Achat bibliothèque (multipart FormData : cart en JSON string, sans operator coché)
        $initRes = $this->postJson('/api/payments/initiate', [
            'nom' => 'Sarah',
            'email' => 'sarah@example.com',
            'numero' => '0708091011',
            'type' => 'cart',
            'totalPrice' => 4000,
            'cart' => [['product_id' => $book->id, 'quantity' => 1, 'itemFrom' => 'bibliotheque']],
        ])->assertStatus(200);

        $reference = $initRes->json('reference');

        $confirmRes = $this->post('/api/payments/confirm-manual', [
            'reference' => $reference,
            'payer_phone' => '0502001122',
            'proof' => $this->fakeProof('depot-wave.png'),
            'nom' => 'Sarah',
            'email' => 'sarah@example.com',
            'numero' => '0708091011',
            'type' => 'cart',
            'totalPrice' => 4000,
            'totalItems' => 1,
            'cart' => json_encode([['product_id' => $book->id, 'quantity' => 1, 'itemFrom' => 'bibliotheque']]),
        ], ['Accept' => 'application/json']);

        $confirmRes->assertStatus(201)
            ->assertJsonPath('status', 'pending_validation');

        // Anti-doublon idempotent
        $this->post('/api/payments/confirm-manual', [
            'reference' => $reference,
            'payer_phone' => '0502001122',
            'proof' => $this->fakeProof('depot-wave-2.png'),
            'nom' => 'Sarah',
            'email' => 'sarah@example.com',
            'numero' => '0708091011',
            'type' => 'cart',
            'totalPrice' => 4000,
            'cart' => json_encode([['product_id' => $book->id, 'quantity' => 1]]),
        ], ['Accept' => 'application/json'])->assertStatus(200)->assertJsonPath('status', 'already_declared');

        $order = Order::where('reference', $reference)->firstOrFail();
        $transaction = Transaction::where('reference', $reference)->firstOrFail();

        $this->assertEquals('pending', $transaction->status);
        $this->assertEquals('pending', $order->resource_delivery_status);
        $this->assertNotEmpty($transaction->metadata['payment_proof_path'] ?? null);
        Storage::disk('public')->assertExists($transaction->metadata['payment_proof_path']);

        Mail::assertSent(AdminManualPaymentNotification::class, function ($mail) {
            return $mail->hasTo('contact@torahdiffusion.ci');
        });
        Mail::assertNotSent(OrderConfirm::class);

        Sanctum::actingAs($this->createSuperAdmin());
        $statsBefore = $this->getJson('/api/transactions/stats')->assertStatus(200);
        $this->assertEquals(0, (float) $statsBefore->json('total_revenue'));

        $this->postJson("/api/orders/{$order->id}/confirm-payment")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertEquals('success', $transaction->fresh()->status);
        $this->assertEquals('sent', $order->fresh()->resource_delivery_status);

        Mail::assertSent(OrderConfirm::class, function ($mail) {
            return $mail->hasTo('sarah@example.com')
                && count($mail->resources) === 1
                && $mail->resources[0]['link'] === 'https://drive.torahdiffusion.ci/tehilim.pdf';
        });

        // 2. Achat purement physique Boutique (aucune ressource bibliothèque) -> not_applicable
        $boutiqueRef = 'TDI-20261209-BOUT01';
        $this->post('/api/payments/confirm-manual', [
            'reference' => $boutiqueRef,
            'payer_phone' => '0701010101',
            'proof' => $this->fakeProof('depot-om.jpg'),
            'nom' => 'gad',
            'email' => 'gad@example.com',
            'numero' => '0701010101',
            'type' => 'cart',
            'totalPrice' => 3000,
            'totalItems' => 1,
            'cart' => json_encode([['product_id' => $physicalProduct->id, 'quantity' => 1, 'itemFrom' => 'boutique']]),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $physicalOrder = Order::where('reference', $boutiqueRef)->firstOrFail();
        $this->assertEquals('not_applicable', $physicalOrder->resource_delivery_status);
        $this->assertFalse((bool) ($physicalOrder->metadata['cart_details'][0]['has_digital_link'] ?? true));

        $this->postJson("/api/orders/{$physicalOrder->id}/confirm-payment")
            ->assertStatus(200);

        Mail::assertSent(OrderConfirm::class, fn ($m) => $m->hasTo('gad@example.com') && empty($m->resources));
    }

    public function test_tsedaka_manual_flow_and_manual_confirmation_mail_trigger()
    {
        Mail::fake();

        $this->post('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-DON001',
            'payer_phone' => '0705112233',
            'proof' => $this->fakeProof(),
            'nom' => 'Moché',
            'prenom' => 'Ben',
            'email' => 'moche@example.com',
            'numero' => '0705112233',
            'montant' => 5000,
            'totalPrice' => 5000,
            'anonymous' => 'false',
            'message' => 'Pour le soutien de la communauté',
            'type' => 'tsedaka',
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $tsedaka = Tsedaka::where('reference', 'TDI-20261209-DON001')->firstOrFail();
        $this->assertEquals('pending', $tsedaka->transaction->status);

        Mail::assertSent(AdminManualPaymentNotification::class, fn ($m) => $m->hasTo('contact@torahdiffusion.ci'));
        Mail::assertNotSent(TsedakaThankYou::class);

        Sanctum::actingAs($this->createSuperAdmin());

        $this->postJson("/api/tsedakas/{$tsedaka->id}/confirm")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertEquals('success', $tsedaka->fresh()->transaction->status);
        Mail::assertSent(TsedakaThankYou::class, fn ($m) => $m->hasTo('moche@example.com'));

        $this->postJson("/api/tsedakas/{$tsedaka->id}/send-confirmation", [
            'email' => 'moche.alt@example.com',
        ])->assertStatus(200);

        Mail::assertSent(TsedakaThankYou::class, fn ($m) => $m->hasTo('moche.alt@example.com'));
    }

    public function test_prayer_request_manual_flow_with_bundled_tsedaka_and_validation()
    {
        Mail::fake();

        $this->post('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-PRI001',
            'payer_phone' => '0504009988',
            'proof' => $this->fakeProof(),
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
        ], ['Accept' => 'application/json'])->assertStatus(201);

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

        $this->post('/api/payments/confirm-manual', [
            'reference' => $regRef,
            'payer_phone' => '0502778899',
            'proof' => $this->fakeProof(),
            'nom' => 'Azoulay',
            'prenom' => 'Yoni',
            'email' => 'yoni@example.com',
            'numero' => '0707070707',
            'password' => 'TorahPass2026!',
            'subscription_plan_id' => $studentPlan->id,
            'payment_step' => 'registration',
            'type' => 'subscription',
            'totalPrice' => 10000,
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $regTx = Transaction::where('reference', $regRef)->firstOrFail();
        $adherent = Adherent::where('email', 'yoni@example.com')->firstOrFail();

        $this->assertArrayNotHasKey('password', $regTx->metadata ?? []);
        $this->assertFalse((bool) $adherent->is_active);
        $this->postJson('/api/adherent/login', [
            'email' => 'yoni@example.com',
            'password' => 'TorahPass2026!',
        ])->assertStatus(403);

        Sanctum::actingAs($this->createSuperAdmin());
        $this->postJson("/api/adherents/{$adherent->id}/confirm-payment")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $adherent->refresh();
        $this->assertTrue((bool) $adherent->is_active);
        $this->assertNotNull($adherent->activeSubscription);
        $this->assertEquals(3, $adherent->activeSubscription->remaining_months);
        Mail::assertSent(SubscriptionWelcomeMail::class, fn ($m) => $m->hasTo('yoni@example.com'));

        $this->postJson('/api/adherent/login', [
            'email' => 'yoni@example.com',
            'password' => 'TorahPass2026!',
        ])->assertStatus(200);

        // Mensualité étudiante
        $this->post('/api/payments/confirm-manual', [
            'reference' => 'TDI-20261209-MENS01',
            'payer_phone' => '0707070707',
            'proof' => $this->fakeProof(),
            'nom' => 'Azoulay',
            'prenom' => 'Yoni',
            'email' => 'yoni@example.com',
            'numero' => '0707070707',
            'password' => 'null',
            'subscription_plan_id' => $studentPlan->id,
            'payment_step' => 'installment',
            'type' => 'subscription',
            'totalPrice' => 5000,
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertEquals(3, $adherent->activeSubscription->fresh()->remaining_months);

        $instTx = Transaction::where('reference', 'TDI-20261209-MENS01')->firstOrFail();

        $this->patchJson("/api/transactions/{$instTx->id}/status", [
            'status' => 'success',
        ])->assertStatus(200);

        $this->assertEquals(2, $adherent->activeSubscription->fresh()->remaining_months);
        Mail::assertSent(InstallmentPaidMail::class, fn ($m) => $m->hasTo('yoni@example.com'));
    }

    public function test_boutique_items_or_polluted_null_links_are_never_sent_as_library_resources()
    {
        Mail::fake();

        $boutiquePage = Page::create(['title' => 'Boutique', 'slug' => 'boutique', 'template' => 'boutique']);
        $boutiqueSection = Section::create(['page_id' => $boutiquePage->id, 'title' => 'Objets', 'order' => 1]);

        $biblioPage = Page::create(['title' => 'Bibliothèque', 'slug' => 'bibliotheque', 'template' => 'boutique']);
        $biblioSection = Section::create(['page_id' => $biblioPage->id, 'title' => 'PDFs', 'order' => 1]);

        // 1. Le modèle Subsection rejette automatiquement "null", "undefined" ou un lien sur un type "produit"
        $productWithFakeNull = Subsection::create([
            'section_id' => $boutiqueSection->id,
            'title' => 'Mezouza Argent',
            'type' => 'produit',
            'prix' => 8000,
            'link' => 'null',
            'order' => 1,
        ]);
        $this->assertNull($productWithFakeNull->fresh()->link);

        $productWithAccidentalUrl = Subsection::create([
            'section_id' => $boutiqueSection->id,
            'title' => 'Plateau Chabbat',
            'type' => 'produit',
            'prix' => 15000,
            'link' => 'https://drive.torahdiffusion.ci/ne-pas-envoyer.pdf',
            'order' => 2,
        ]);
        $this->assertNull($productWithAccidentalUrl->fresh()->link);

        // 2. Même si une ancienne ligne en base était déjà corrompue via SQL brut ("null" ou ressource placée dans Boutique)
        $legacyPollutedBoutiqueItem = Subsection::create([
            'section_id' => $boutiqueSection->id,
            'title' => 'Livre Physique Boutique',
            'type' => 'ressource',
            'prix' => 6000,
            'order' => 3,
        ]);
        \Illuminate\Support\Facades\DB::table('subsections')
            ->where('id', $productWithFakeNull->id)
            ->update(['link' => 'null']);
        \Illuminate\Support\Facades\DB::table('subsections')
            ->where('id', $legacyPollutedBoutiqueItem->id)
            ->update(['link' => 'https://drive.torahdiffusion.ci/erreur-boutique.pdf']);

        $realEbook = Subsection::create([
            'section_id' => $biblioSection->id,
            'title' => 'Brochure Halakha PDF',
            'type' => 'ressource',
            'prix' => 3000,
            'link' => 'https://drive.torahdiffusion.ci/halakha.pdf',
            'order' => 1,
        ]);

        // Panier mixte : 2 articles Boutique corrompus + 1 vraie ressource Bibliothèque
        $mixedRef = 'TDI-20261209-MIXED1';
        $this->post('/api/payments/confirm-manual', [
            'reference' => $mixedRef,
            'payer_phone' => '0709090909',
            'proof' => $this->fakeProof('mixed.jpg'),
            'nom' => 'Ruben',
            'email' => 'ruben@example.com',
            'numero' => '0709090909',
            'type' => 'cart',
            'totalPrice' => 17000,
            'totalItems' => 3,
            'cart' => json_encode([
                ['product_id' => $productWithFakeNull->id, 'quantity' => 1, 'itemFrom' => 'boutique'],
                ['product_id' => $legacyPollutedBoutiqueItem->id, 'quantity' => 1, 'itemFrom' => 'boutique'],
                ['product_id' => $realEbook->id, 'quantity' => 1, 'itemFrom' => 'bibliotheque'],
            ]),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $order = Order::where('reference', $mixedRef)->firstOrFail();

        Sanctum::actingAs($this->createSuperAdmin());
        $this->postJson("/api/orders/{$order->id}/confirm-payment")->assertStatus(200);

        // Seule la vraie ressource Bibliothèque doit être envoyée dans le mail (jamais les articles Boutique)
        Mail::assertSent(OrderConfirm::class, function (OrderConfirm $mail) {
            return $mail->hasTo('ruben@example.com')
                && count($mail->resources) === 1
                && $mail->resources[0]['title'] === 'Brochure Halakha PDF'
                && $mail->resources[0]['link'] === 'https://drive.torahdiffusion.ci/halakha.pdf';
        });
    }
}
