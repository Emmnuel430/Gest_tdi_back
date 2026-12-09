<?php

namespace App\Actions;

use App\Jobs\SendLibraryResourcesJob;
use App\Mail\PrayerRequestValidated;
use App\Mail\TsedakaThankYou;
use App\Models\Adherent;
use App\Models\Order;
use App\Models\PrayerRequest;
use App\Models\Transaction;
use App\Models\Tsedaka;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ConfirmManualTransaction
{
    /**
     * Valide de manière idempotente et atomique une transaction Mobile Money en attente
     * et déclenche la livraison métier + l'email de confirmation au client.
     */
    public function execute(Transaction $transaction, $validator = null): array
    {
        if ($transaction->status === 'success') {
            return [
                'status' => 'already_confirmed',
                'message' => 'Cette transaction est déjà validée.',
                'transaction' => $transaction,
            ];
        }

        if ($transaction->status === 'refunded') {
            return [
                'status' => 'error',
                'code' => 400,
                'message' => 'Transaction déjà remboursée.',
            ];
        }

        return DB::transaction(function () use ($transaction, $validator) {
            $transaction->loadMissing('transactionable');

            $metadata = $transaction->metadata ?? [];
            $metadata['validated_at'] = now()->toIso8601String();
            if ($validator) {
                $metadata['validated_by'] = $validator->id ?? null;
                $metadata['validated_by_name'] = $validator->name ?? null;
            }

            switch ($transaction->type) {
                case 'cart':
                    $transaction->update([
                        'status' => 'success',
                        'metadata' => $metadata,
                    ]);

                    $order = $transaction->transactionable instanceof Order
                        ? $transaction->transactionable
                        : Order::where('reference', $transaction->reference)->first();

                    if (! $order) {
                        app(HandleCartPayment::class)->execute($transaction, $metadata);
                    } else {
                        if (! $transaction->transactionable_id) {
                            $transaction->transactionable()->associate($order)->save();
                        }
                        SendLibraryResourcesJob::dispatchAfterResponse($order);
                    }
                    break;

                case 'tsedaka':
                    $transaction->update([
                        'status' => 'success',
                        'metadata' => $metadata,
                    ]);

                    $tsedaka = $transaction->transactionable instanceof Tsedaka
                        ? $transaction->transactionable
                        : Tsedaka::where('reference', $transaction->reference)->first();

                    if (! $tsedaka) {
                        app(HandleTsedaka::class)->execute($transaction, $metadata);
                    } else {
                        if (! $transaction->transactionable_id) {
                            $transaction->transactionable()->associate($tsedaka)->save();
                        }

                        dispatch(function () use ($tsedaka) {
                            try {
                                if ($tsedaka->email) {
                                    Mail::to($tsedaka->email)->send(new TsedakaThankYou($tsedaka));
                                }
                            } catch (\Throwable $e) {
                                Log::warning('Tsedaka confirmation mail failed: '.$e->getMessage());
                            }
                        })->afterResponse();
                    }
                    break;

                case 'prayer-request':
                    $transaction->update([
                        'status' => 'success',
                        'metadata' => $metadata,
                    ]);

                    $prayer = $transaction->transactionable instanceof PrayerRequest
                        ? $transaction->transactionable
                        : null;

                    if (! $prayer) {
                        app(HandlePrayerRequest::class)->execute($transaction, $metadata);
                    } else {
                        $wasValidated = (bool) $prayer->is_validated;
                        $prayer->update(['is_validated' => true]);

                        $customFields = $metadata['custom_fields'] ?? [];
                        $montantTsedaka = (float) ($customFields['montant_tsedaka'] ?? $metadata['montant_tsedaka'] ?? 0);
                        if ($montantTsedaka > 0) {
                            $tsedakaRef = $transaction->reference.'-TSEDAKA';
                            if (! Tsedaka::where('reference', $tsedakaRef)->exists()) {
                                Tsedaka::create([
                                    'reference' => $tsedakaRef,
                                    'nom' => $prayer->nom,
                                    'prenom' => $prayer->prenom,
                                    'email' => $prayer->email,
                                    'numero' => $prayer->numero,
                                    'montant' => (int) round($montantTsedaka),
                                    'anonymous' => false,
                                    'message' => "Tsedaka associée à la demande de prière : {$prayer->objet}",
                                ]);
                            }
                        }

                        if (! $wasValidated && $prayer->email) {
                            dispatch(function () use ($prayer) {
                                try {
                                    Mail::to($prayer->email)->send(new PrayerRequestValidated($prayer));
                                } catch (\Throwable $e) {
                                    Log::warning('Prayer request confirmation mail failed: '.$e->getMessage());
                                }
                            })->afterResponse();
                        }
                    }
                    break;

                case 'subscription':
                    $email = $transaction->email ?? ($metadata['email'] ?? null);
                    $adherent = $transaction->transactionable instanceof Adherent
                        ? $transaction->transactionable
                        : ($email ? Adherent::where('email', $email)->first() : null);

                    // Si nouvelle inscription créée en attente (is_active = false), activer le compte
                    if ($adherent && ! $adherent->is_active) {
                        $adherent->update(['is_active' => true]);
                    }

                    $metadata['email'] = $email;
                    $metadata['nom'] = $metadata['nom'] ?? ($adherent?->nom ?? $transaction->nom);
                    $metadata['prenom'] = $metadata['prenom'] ?? ($adherent?->prenom ?? '');
                    $metadata['numero'] = $metadata['numero'] ?? ($adherent?->contact ?? $transaction->numero);

                    $result = app(HandleSubscription::class)->execute($transaction, $metadata);
                    if (is_array($result) && ($result['status'] ?? null) === 'error') {
                        return $result;
                    }

                    $transaction->refresh();
                    $mergedMeta = array_merge($transaction->metadata ?? [], $metadata);
                    $transaction->update([
                        'status' => 'success',
                        'metadata' => $mergedMeta,
                    ]);
                    break;

                default:
                    $transaction->update([
                        'status' => 'success',
                        'metadata' => $metadata,
                    ]);
                    break;
            }

            return [
                'status' => 'ok',
                'message' => 'Paiement validé et notification envoyée.',
                'transaction' => $transaction->fresh(['transactionable']),
            ];
        });
    }
}
