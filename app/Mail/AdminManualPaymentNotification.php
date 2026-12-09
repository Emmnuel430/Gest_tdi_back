<?php

namespace App\Mail;

use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class AdminManualPaymentNotification extends Mailable
{
    use Queueable, SerializesModels;

    public Transaction $transaction;

    public array $summary;

    public function __construct(Transaction $transaction, array $summary = [])
    {
        $this->transaction = $transaction;
        $this->summary = $summary;
    }

    public function build()
    {
        $typeLabels = [
            'cart' => 'Commande Boutique / Bibliothèque',
            'tsedaka' => 'Don (Tsedaka)',
            'prayer-request' => 'Demande de prière',
            'subscription' => 'Abonnement Adhérent',
        ];

        $typeLabel = $typeLabels[$this->transaction->type] ?? ucfirst((string) $this->transaction->type);
        $formattedAmount = number_format((float) $this->transaction->amount, 0, ',', ' ');
        $operatorLabel = $this->summary['operator_label']
            ?? ($this->transaction->metadata['mobile_money_operator_label'] ?? 'Mobile Money');
        $clientName = $this->transaction->nom ?: 'Client';

        $backofficeRoutes = [
            'cart' => '/admin-tdi/orders',
            'tsedaka' => '/admin-tdi/tsedakas',
            'prayer-request' => '/admin-tdi/prayer-requests',
            'subscription' => '/admin-tdi/adherents',
        ];
        $baseUrl = rtrim((string) config('app.app_members_url', 'http://localhost:3001'), '/');
        $backofficeUrl = $baseUrl.($backofficeRoutes[$this->transaction->type] ?? '/admin-tdi/transactions');

        $mailable = $this
            ->subject("[Paiement Mobile Money - {$typeLabel}] {$formattedAmount} FCFA — {$clientName} ({$operatorLabel})")
            ->view('emails.admin.manual_payment_notification')
            ->text('emails.admin.manual_payment_notification_plain')
            ->with([
                'typeLabel' => $typeLabel,
                'formattedAmount' => $formattedAmount,
                'operatorLabel' => $operatorLabel,
                'backofficeUrl' => $backofficeUrl,
            ]);

        if (! empty($this->transaction->email)) {
            $mailable->replyTo($this->transaction->email, $clientName);
        }

        // 📸 Joindre la capture d'écran du dépôt Mobile Money
        $proofPath = $this->summary['payment_proof_path']
            ?? ($this->transaction->metadata['payment_proof_path'] ?? null);

        if ($proofPath && Storage::disk('public')->exists($proofPath)) {
            $mailable->attachFromStorageDisk(
                'public',
                $proofPath,
                'capture-depot-'.$this->transaction->reference.'.'.pathinfo($proofPath, PATHINFO_EXTENSION)
            );
        }

        return $mailable;
    }
}
