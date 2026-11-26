<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\ProfitReport;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use App\Models\ventes;
use App\Models\RecuDette;
use App\Models\transactions_caisses;

class RapportController extends Controller
{
    public function credits(): JsonResponse
    {
        $sales = ventes::query()
            ->with(['client', 'vendeur', 'deviseVente'])
            ->where('reste_a_payer', '>', 0)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->map(function (ventes $sale) {
                if (! $sale->type_paiement) {
                    $sale->type_paiement = (float) $sale->montant_paye > 0 ? 'avance' : 'credit';
                }

                return $sale;
            });

        $totalsByCurrency = $sales
            ->groupBy(fn (ventes $sale) => $sale->devise_vente_id ?? 'inconnue')
            ->map(function ($currencySales) {
                $currency = $currencySales->first()->deviseVente;

                return [
                    'devise' => $currency,
                    'nombre_ventes' => $currencySales->count(),
                    'total_restant' => $currencySales->sum(fn (ventes $sale) => (float) $sale->reste_a_payer),
                ];
            })
            ->values();

        $receipts = RecuDette::orderByDesc('created_at')->get()
            ->map(fn (RecuDette $receipt) => $receipt->document());
        $historical = transactions_caisses::with(['caisse.devise', 'creator', 'vente.client'])
            ->where('reference_type', 'vente')
            ->where('type', 'entree')
            ->where('description', 'like', RecuDette::LEGACY_DESCRIPTION . '%')
            ->get()
            ->map([RecuDette::class, 'legacyDetails']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'ventes' => $sales,
                'nombre_clients' => $sales->pluck('id_client')->unique()->count(),
                'nombre_ventes' => $sales->count(),
                'totaux_par_devise' => $totalsByCurrency,
                'reglements' => $receipts->concat($historical)->sortByDesc('date')->values(),
            ],
        ]);
    }

    public function recapJournalier(): JsonResponse
    {
        $recap = DB::table('v_recap_journalier')->first();

        return response()->json([
            'status' => 'success',
            'data' => $recap,
        ]);
    }

    public function etatCaisses(): JsonResponse
    {
        $caisses = DB::table('v_etat_caisses')->orderBy('devise_code')->get();

        return response()->json([
            'status' => 'success',
            'data' => $caisses,
        ]);
    }

    public function chiffreAffaires(Request $request): JsonResponse
    {
        $query = DB::table('v_chiffre_affaires');

        // Accept both French param names (date_debut/date_fin) and generic start/end
        $start = $request->query('date_debut') ?? $request->query('start');
        $end = $request->query('date_fin') ?? $request->query('end');

        if ($start) {
            $query->whereDate('date_vente', '>=', $start);
        }

        if ($end) {
            $query->whereDate('date_vente', '<=', $end);
        }

        if ($request->filled('devise_code')) {
            $query->where('devise_code', $request->string('devise_code'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('date_vente')->get(),
        ]);
    }

    public function beneficePeriod(Request $request, ProfitReport $report): JsonResponse
    {
        return $this->profitResponse($request, $report, 'day');
    }

    public function beneficeProduit(Request $request, ProfitReport $report): JsonResponse
    {
        return $this->profitResponse($request, $report, 'product');
    }

    private function profitResponse(Request $request, ProfitReport $report, string $group): JsonResponse
    {
        $filters = validator([
            'start' => $request->query('date_debut') ?? $request->query('start'),
            'end' => $request->query('date_fin') ?? $request->query('end'),
            'devise_id' => $request->query('devise_id'),
            'devise_code' => $request->query('devise_code'),
        ], [
            'start' => 'nullable|date_format:Y-m-d',
            'end' => 'nullable|date_format:Y-m-d|after_or_equal:start',
            'devise_id' => 'nullable|integer|exists:devises,id',
            'devise_code' => 'nullable|string|exists:devises,code',
        ])->validate();

        $target = $filters['devise_id'] ?? null;
        if ($target === null && isset($filters['devise_code'])) {
            $target = DB::table('devises')->where('code', $filters['devise_code'])->value('id');
        }

        $result = $report->rows($filters['start'], $filters['end'], $target === null ? null : (int) $target, $group);
        if ($group === 'margin') {
            $result['data'] = array_map(static function (array $row): array {
                $quantity = BigDecimal::of($row['quantite_vendue']);
                $revenue = BigDecimal::of($row['chiffre_affaires']);
                $profit = BigDecimal::of($row['benefice_total']);
                $unit = static fn (BigDecimal $amount) => $quantity->isPositive()
                    ? (string) $amount->dividedBy($quantity, 8, RoundingMode::HALF_UP)
                    : null;

                return $row + [
                    'id' => $row['id_produit'],
                    'code' => $row['produit_code'],
                    'nom' => $row['produit_nom'],
                    'prix_vente_moyen' => $unit($revenue),
                    'prix_achat_moyen' => $unit(BigDecimal::of($row['cout_fifo'])),
                    'marge_unitaire' => $unit($profit),
                    'marge_pourcentage' => $revenue->isPositive()
                        ? (string) $profit->multipliedBy(100)->dividedBy($revenue, 8, RoundingMode::HALF_UP)
                        : null,
                ];
            }, $result['data']);
            usort($result['data'], static fn ($a, $b) => match (true) {
                $a['marge_pourcentage'] === null => $b['marge_pourcentage'] === null ? 0 : 1,
                $b['marge_pourcentage'] === null => -1,
                default => BigDecimal::of($b['marge_pourcentage'])->compareTo($a['marge_pourcentage']),
            });
            $result['data'] = array_slice($result['data'], 0, max(1, min((int) $request->query('limit', 50), 100)));
        } elseif ($group === 'day') {
            usort($result['data'], fn ($a, $b) => strcmp($b['date_vente'], $a['date_vente']) ?: $a['devise_id'] <=> $b['devise_id']);
        } else {
            usort($result['data'], fn ($a, $b) => ($target === null ? $a['devise_id'] <=> $b['devise_id'] : 0)
                ?: BigDecimal::of($b['benefice_total'])->compareTo($a['benefice_total']));
            $limit = max(1, min((int) $request->query('limit', 50), 500));
            $result['data'] = array_slice($result['data'], 0, $limit);
        }

        return response()->json(['status' => 'success', ...$result]);
    }

    public function topProduits(Request $request): JsonResponse
    {
        $limit = max(1, min((int) $request->query('limit', 10), 100));

        $produits = DB::table('produits as p')
            ->join('categories as c', 'c.id', '=', 'p.categorie_id')
            ->join('ligne_ventes as lv', 'lv.id_produit', '=', 'p.id')
            ->select('p.id', 'p.code', 'p.nom', 'c.nom as categorie_nom')
            ->selectRaw('COUNT(DISTINCT lv.id_vente) as nombre_ventes')
            ->selectRaw('SUM(lv.quantite * COALESCE(lv.facteur_conversion, 1)) as quantite_vendue')
            ->selectRaw('SUM(lv.quantite * lv.prix_vente) as chiffre_affaires')
            ->groupBy('p.id', 'p.code', 'p.nom', 'c.nom')
            ->orderByDesc('chiffre_affaires')
            ->limit($limit)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $produits,
        ]);
    }

    public function lotsExpiration(Request $request): JsonResponse
    {
        $query = DB::table('v_lots_expiration');

        if ($request->filled('statut_expiration')) {
            $query->where('statut_expiration', $request->string('statut_expiration'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('date_expiration')->get(),
        ]);
    }

    public function margeProduit(Request $request, ProfitReport $report): JsonResponse
    {
        return $this->profitResponse($request, $report, 'margin');
    }

    public function mouvementsCaisse(Request $request): JsonResponse
    {
        $query = DB::table('v_mouvements_caisse');

        if ($request->filled('devise_code')) {
            $query->where('devise_code', $request->string('devise_code'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }
        if ($request->filled('date_debut')) {
            $query->whereDate('date_mouvement', '>=', $request->date('date_debut'));
        }
        if ($request->filled('date_fin')) {
            $query->whereDate('date_mouvement', '<=', $request->date('date_fin'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('date_mouvement')->get(),
        ]);
    }
}
