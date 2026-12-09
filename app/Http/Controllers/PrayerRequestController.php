<?php

namespace App\Http\Controllers;

use App\Actions\ConfirmManualTransaction;
use App\Mail\PrayerRequestValidated;
use App\Models\PrayerRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class PrayerRequestController extends Controller
{
    /**
     * Dette #10 : Support de la pagination tout en conservant la clé `data` attendue par le front-office.
     */
    public function index(Request $request)
    {
        $query = PrayerRequest::with([
            'transactions' => function ($query) {
                $query->latest();
            },
        ])->latest();

        $paginator = $query->paginate($request->integer('per_page', 25));

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Dette #09 : Implémentation de la méthode validatePrayerRequest appelée par POST /prayer-requests/{id}/validate.
     */
    public function validatePrayerRequest(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $prayer = PrayerRequest::with('transactions')->findOrFail($id);
            $pendingTx = $prayer->transactions->firstWhere('status', 'pending');

            if ($pendingTx) {
                $result = app(ConfirmManualTransaction::class)->execute($pendingTx, $request->user());
                if (($result['status'] ?? null) === 'error') {
                    return response()->json([
                        'success' => false,
                        'message' => $result['message'] ?? 'Impossible de valider cette demande.',
                    ], $result['code'] ?? 400);
                }
            } elseif (! $prayer->is_validated) {
                $prayer->is_validated = true;
                $prayer->save();

                if ($prayer->email) {
                    dispatch(function () use ($prayer) {
                        try {
                            Mail::to($prayer->email)->send(new PrayerRequestValidated($prayer));
                        } catch (\Throwable $e) {
                            Log::warning('Validation email failed for prayer request #'.$prayer->id.': '.$e->getMessage());
                        }
                    });
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Demande de prière validée et email de confirmation envoyé.',
                'data' => $prayer->fresh(['transactions']),
            ]);
        });
    }

    /**
     * Renvoyer manuellement l'email de confirmation d'une demande de prière.
     */
    public function sendConfirmation(Request $request, $id)
    {
        $request->validate([
            'email' => 'nullable|email',
        ]);

        $prayer = PrayerRequest::with('transactions')->findOrFail($id);
        $targetEmail = $request->email ?: $prayer->email;

        if (! $targetEmail) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune adresse email destinataire disponible.',
            ], 422);
        }

        try {
            Mail::to($targetEmail)->send(new PrayerRequestValidated($prayer));
        } catch (\Throwable $e) {
            Log::error("Échec d'envoi du mail de prière #{$prayer->id}: ".$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => "Échec d'envoi de l'email : ".$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "Email de confirmation envoyé à {$targetEmail}.",
            'data' => $prayer,
        ]);
    }

    public function destroy($id)
    {
        $prayer = PrayerRequest::findOrFail($id);
        $prayer->delete();

        return response()->json(['status' => 'deleted', 'message' => 'Demande de prière supprimée avec succès']);
    }
}
