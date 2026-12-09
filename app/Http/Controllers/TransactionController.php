<?php

namespace App\Http\Controllers;

use App\Actions\ConfirmManualTransaction;
use App\Models\Order;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    /**
     * LIST (pagination + filtres)
     */
    public function index(Request $request)
    {
        $query = Transaction::query();

        // Filtres optionnels
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // tri récent par défaut
        $transactions = $query
            ->latest()
            ->paginate(15);

        return response()->json($transactions);
    }

    /**
     * CHANGE STATUS (validation Mobile Money, rejet ou remboursement)
     */
    public function changeStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:success,failed,refunded',
        ]);

        $transaction = Transaction::with('transactionable')->findOrFail($id);

        if ($transaction->status === 'refunded') {
            return response()->json([
                'message' => 'Transaction déjà remboursée',
            ], 400);
        }

        if ($request->status === 'success' && $transaction->status !== 'success') {
            $result = app(ConfirmManualTransaction::class)->execute($transaction, $request->user());

            if (($result['status'] ?? null) === 'error') {
                return response()->json([
                    'message' => $result['message'] ?? 'Impossible de valider cette transaction.',
                ], $result['code'] ?? 400);
            }

            return response()->json([
                'message' => $result['message'] ?? 'Paiement validé et email client envoyé.',
                'transaction' => $result['transaction'] ?? $transaction->fresh(),
            ]);
        }

        DB::transaction(function () use ($request, $transaction) {
            $transaction->update([
                'status' => $request->status,
            ]);

            if (
                $request->status === 'failed'
                && $transaction->transactionable instanceof Order
                && $transaction->transactionable->status === 'pending'
            ) {
                $transaction->transactionable->update(['status' => 'canceled']);
            }
        });

        return response()->json([
            'message' => 'Statut mis à jour',
            'transaction' => $transaction->fresh(),
        ]);
    }

    /**
     * STATS / CHARTS
     */
    public function stats()
    {
        // Revenus par type
        $revenueByType = Transaction::select(
            'type',
            DB::raw('SUM(amount) as total')
        )
            ->where('status', 'success')
            ->groupBy('type')
            ->get();

        // Répartition (count)
        $countByType = Transaction::select(
            'type',
            DB::raw('COUNT(*) as total')
        )
            ->where('status', 'success')
            ->groupBy('type')
            ->get();

        $monthExpression = DB::getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', created_at)"
            : "DATE_FORMAT(created_at, '%Y-%m')";

        // Revenus par mois + type
        $revenueOverTime = Transaction::select(
            DB::raw("{$monthExpression} as month"),
            'type',
            DB::raw('SUM(amount) as total')
        )
            ->whereBetween('created_at', [
                now()->subYear(),
                now(),
            ])
            ->where('status', 'success')
            ->groupBy('month', 'type')
            ->orderBy('month', 'asc')
            ->get();

        // revenu total
        $totalRevenue = Transaction::success()->sum('amount');

        return response()->json([
            'revenue_by_type' => $revenueByType,
            'count_by_type' => $countByType,
            'revenue_over_time' => $revenueOverTime,
            'total_revenue' => $totalRevenue,
        ]);
    }
}
