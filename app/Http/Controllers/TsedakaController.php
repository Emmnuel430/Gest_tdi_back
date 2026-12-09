<?php

namespace App\Http\Controllers;

use App\Actions\ConfirmManualTransaction;
use App\Mail\TsedakaThankYou;
use App\Models\Transaction;
use App\Models\Tsedaka;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class TsedakaController extends Controller
{
    public function list()
    {
        $tsedakas = Tsedaka::with('transaction')->latest()->get();

        return response()->json([
            'success' => true,
            'data' => $tsedakas,
        ]);
    }

    /**
     * Valider le paiement Mobile Money d'un don (Tsedaka) et envoyer le mail de remerciement.
     */
    public function confirm(Request $request, $id)
    {
        $tsedaka = Tsedaka::with('transaction')->findOrFail($id);
        $transaction = $tsedaka->transaction
            ?? Transaction::where('reference', $tsedaka->reference)->latest()->first();

        if (! $transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune transaction associée à ce don.',
            ], 404);
        }

        $result = app(ConfirmManualTransaction::class)->execute($transaction, $request->user());

        if (($result['status'] ?? null) === 'error') {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Impossible de valider ce don.',
            ], $result['code'] ?? 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Don confirmé et email de remerciement envoyé.',
            'data' => $tsedaka->fresh(['transaction']),
        ]);
    }

    /**
     * Envoyer ou renvoyer manuellement l'email de confirmation de réception du don.
     */
    public function sendConfirmation(Request $request, $id)
    {
        $request->validate([
            'email' => 'nullable|email',
        ]);

        $tsedaka = Tsedaka::with('transaction')->findOrFail($id);
        $targetEmail = $request->email ?: $tsedaka->email;

        if (! $targetEmail) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune adresse email destinataire disponible pour ce don.',
            ], 422);
        }

        try {
            Mail::to($targetEmail)->send(new TsedakaThankYou($tsedaka));
        } catch (\Throwable $e) {
            Log::error("Échec d'envoi du mail de remerciement Tsedaka #{$tsedaka->id}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => "Échec d'envoi de l'email : ".$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "Email de confirmation de réception du don envoyé à {$targetEmail}.",
            'data' => $tsedaka->fresh(['transaction']),
        ]);
    }
}
