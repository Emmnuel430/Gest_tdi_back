<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProfileRequest;
use App\Http\Resources\AdherentResource;
use App\Mail\AdherentValidatedMail;
use App\Models\Adherent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class AdherentController extends Controller
{
    public function index(Request $request)
    {
        $query = Adherent::with([
            'activeSubscription.plan',
            'activeSubscription.transactions',
            'pendingTransactions',
        ])->orderByDesc('created_at');

        if ($request->has('page') || $request->has('per_page')) {
            return $query->paginate($request->integer('per_page', 50));
        }

        return $query->get();
    }

    public function destroy($id)
    {
        $adherent = Adherent::findOrFail($id);
        $adherent->delete();

        return response()->json(['status' => 'deleted', 'message' => 'Adhérent supprimé avec succès']);
    }

    public function toggleValidateAdherent($id)
    {
        $adherent = Adherent::findOrFail($id);

        // toggle
        $adherent->is_active = ! $adherent->is_active;
        $adherent->save();

        // 📩 mail uniquement si validé
        if ($adherent->is_active) {
            dispatch(function () use ($adherent) {
                try {
                    Mail::to($adherent->email)->send(
                        new AdherentValidatedMail($adherent)
                    );
                } catch (\Exception $e) {
                    Log::error($e->getMessage());
                }
            });
        }

        return response()->json([
            'message' => $adherent->is_active
                ? 'Compte activé'
                : 'Compte désactivé',
            'data' => $adherent,
        ]);
    }

    public function update(Request $request, $id)
    {
        $adherent = Adherent::findOrFail($id);

        $validated = $request->validate([
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => 'required|email|unique:adherents,email,'.$adherent->id,
            'contact' => 'nullable|string',
        ]);

        // 🧠 Mise à jour
        $adherent->update($validated);

        return response()->json([
            'message' => 'Adhérent mis à jour avec succès',
            'data' => $adherent,
        ]);
    }

    public function show($id)
    {
        $adherent = Adherent::with([
            'profile',
            'activeSubscription.plan',
            'activeSubscription.transactions',
            'pendingTransactions',
        ])->findOrFail($id);

        return response()->json(['data' => $adherent]);
    }

    public function confirmPayment(Request $request, $id)
    {
        $request->validate([
            'transaction_id' => 'nullable|integer|exists:transactions,id',
        ]);

        $adherent = Adherent::with([
            'activeSubscription.transactions',
            'pendingTransactions',
        ])->findOrFail($id);

        $transaction = null;
        if ($request->filled('transaction_id')) {
            $transaction = \App\Models\Transaction::find($request->integer('transaction_id'));
        }

        if (! $transaction) {
            $transaction = $adherent->pendingTransactions->first()
                ?? $adherent->activeSubscription?->transactions?->firstWhere('status', 'pending')
                ?? \App\Models\Transaction::where('type', 'subscription')
                    ->where('status', 'pending')
                    ->where('email', $adherent->email)
                    ->latest()
                    ->first();
        }

        if (! $transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Aucun paiement en attente trouvé pour cet adhérent.',
            ], 404);
        }

        $result = app(\App\Actions\ConfirmManualTransaction::class)->execute($transaction, $request->user());

        if (($result['status'] ?? null) === 'error') {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Impossible de valider ce paiement.',
            ], $result['code'] ?? 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Paiement adhérent validé et email de confirmation envoyé.',
            'data' => $adherent->fresh([
                'profile',
                'activeSubscription.plan',
                'activeSubscription.transactions',
                'pendingTransactions',
            ]),
        ]);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required',
            'password' => 'required',
        ]);

        $adherent = Adherent::where('email', $request->email)->first();

        if (! $adherent || ! Hash::check($request->password, $adherent->password)) {
            return response()->json(['error' => 'Email ou mot de passe incorrect'], 401);
        }

        if (! $adherent->is_active) {
            return response()->json(['message' => 'Ce compte n\'est pas valide ou a été désactivé. Contactez l\'administration si nécessaire.'], 403);
        }
        $adherent->load('activeSubscription.plan');

        $token = $adherent->createToken('auth_token')->plainTextToken;
        $cookie = Cookie::make(
            'auth_token',
            $token,
            60 * 24,
            '/',
            null,
            app()->environment('production'),
            true,
            false,
            'Lax'
        );

        return response()->json([
            'token' => $token,
            'adherent' => new AdherentResource($adherent),
        ])->withCookie($cookie);
    }

    public function updateProfile(StoreProfileRequest $request)
    {
        $adherent = auth()->user();

        DB::transaction(function () use ($adherent, $request) {
            $data = $request->validated();

            if ($request->filled('new_password')) {
                if (! Hash::check($request->input('old_password'), $adherent->password)) {
                    throw ValidationException::withMessages([
                        'old_password' => ['Mot de passe actuel incorrect.'],
                    ]);
                }

                $adherent->update([
                    'password' => Hash::make($request->input('new_password')),
                ]);
            }

            if ($request->filled('contact')) {
                $adherent->update([
                    'contact' => $request->input('contact'),
                ]);
            }

            $profileData = collect($data)
                ->except(['old_password', 'new_password'])
                ->toArray();

            $adherent->profile()->updateOrCreate(
                ['adherent_id' => $adherent->id],
                $profileData
            );

            if ($request->boolean('is_final_step')) {
                $adherent->update([
                    'profile_completed' => true,
                ]);
            }
        });

        $adherent->load('profile');

        return response()->json([
            'message' => 'Progression enregistrée',
            'profile_completed' => $adherent->profile_completed,
            'profile' => $adherent->profile,
        ]);
    }

    public function me(Request $request)
    {
        $adherent = $request->user()->load([
            'profile',
            'activeSubscription.plan',
            'activeSubscription.transactions',
        ]);

        return response()->json([
            'adherent' => new AdherentResource($adherent),
        ]);
    }
}
