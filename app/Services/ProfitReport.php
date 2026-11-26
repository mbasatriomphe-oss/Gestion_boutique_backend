<?php

namespace App\Services;

use App\Models\devise;
use App\Models\ligne_retours;
use App\Models\lots;
use App\Models\taux;
use App\Models\ventes;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProfitReport
{
    private array $rates = [];

    public function rows(?string $start, ?string $end, ?int $target, string $group, ?Builder $sales = null): array
    {
        return DB::transaction(fn () => $this->calculate($start, $end, $target, $group, $sales ?? ventes::query()));
    }

    private function calculate(?string $start, ?string $end, ?int $target, string $group, Builder $sales): array
    {
        $this->rates = [];
        $groups = [];
        $totals = [];
        $add = function ($date, $product, $currency, $quantity, $revenue, $cost) use (&$groups, &$totals, $target, $group) {
            $key = $group === 'day' ? $date : $product->id;
            $currencyId = $target ?? $currency;
            $fields = $group === 'day' ? ['date_vente' => $date] : [
                'id_produit' => $product->id,
                'produit_code' => $product->code,
                'produit_nom' => $product->nom,
            ];
            $fields['devise_id'] = $currencyId;
            $groupKey = "$key|$currencyId";

            foreach (['quantite_vendue' => $quantity, 'chiffre_affaires' => $revenue, 'cout_fifo' => $cost] as $field => $value) {
                $groups[$groupKey][$field] = ($groups[$groupKey][$field] ?? BigRational::zero())->plus($value)->simplified();
                $totals[$currencyId][$field] = ($totals[$currencyId][$field] ?? BigRational::zero())->plus($value)->simplified();
            }

            $groups[$groupKey] += $fields;
            $totals[$currencyId]['devise_id'] = $currencyId;
        };

        $saleRows = (clone $sales)->with([
            'lignes.produit',
            'lignes.mouvementsStock' => fn ($query) => $query->where('type_mouvement', 'sortie'),
            'lignes.mouvementsStock.lot.ligneApprovisionnement',
        ])->when($start, fn ($query) => $query->where('date', '>=', $start))
            ->when($end, fn ($query) => $query->where('date', '<=', $end));

        foreach ($saleRows->lazyById(250) as $sale) {
            $date = $sale->date->toDateString();
            foreach ($sale->lignes as $line) {
                $currency = (int) ($line->id_devise ?? $sale->devise_vente_id);
                $quantity = BigRational::of($line->quantite);
                $stockQuantity = BigRational::of($line->quantite_stock ?? $quantity->multipliedBy($line->facteur_conversion ?? '1'));
                $issued = BigRational::zero();
                $cost = BigRational::zero();
                foreach ($line->mouvementsStock as $movement) {
                    $taken = BigRational::of((string) $movement->quantite);
                    if (! $taken->isPositive() || (int) $movement->lot?->id_produit !== (int) $line->id_produit) {
                        $this->incomplete("Quantité FIFO invalide pour la ligne de vente #{$line->id}.");
                    }
                    $issued = $issued->plus($taken);
                    $cost = $cost->plus($this->lotCost($movement->lot, $taken, $target ?? $currency, $date))->simplified();
                }
                if (! $stockQuantity->isPositive() || ! $issued->isEqualTo($stockQuantity)) {
                    $this->incomplete("Sorties FIFO incomplètes pour la ligne de vente #{$line->id}.");
                }

                $revenue = $this->convert($quantity->multipliedBy($line->prix_vente), $currency, $target ?? $currency, $date);
                $add($date, $line->produit, $currency, $stockQuantity, $revenue, $cost);
            }
        }

        $returns = ligne_retours::query()->with(['retour', 'produit', 'ligneVente.vente', 'ligneVente.mouvementsStock', 'lot', 'mouvementsStock.lot.ligneApprovisionnement'])
            ->whereHas('retour', function ($query) use ($sales, $start, $end) {
                $query->whereIn('id_vente', (clone $sales)->select('ventes.id'))
                    ->when($start, fn ($query) => $query->where('date_retour', '>=', $start))
                    ->when($end, fn ($query) => $query->where('date_retour', '<=', $end));
            });

        foreach ($returns->lazyById(250) as $line) {
            $date = $line->retour->date_retour->toDateString();
            $original = $line->ligneVente;
            if (! $original || (int) $original->id_vente !== (int) $line->retour->id_vente
                || (int) $original->id_produit !== (int) $line->id_produit
                || (int) $line->lot?->id_produit !== (int) $line->id_produit) {
                $this->incomplete("Vente ou lot d’origine incohérent pour le retour #{$line->id}.");
            }
            $saleDate = $original->vente->date->toDateString();
            $currency = (int) $line->id_devise;
            $output = $target ?? (int) ($original->id_devise ?? $original->vente->devise_vente_id);
            $quantity = BigRational::of((string) $line->quantite_retournee);
            $originalQuantity = BigRational::zero();
            foreach ($original->mouvementsStock as $movement) {
                if ($movement->type_mouvement === 'sortie' && (int) $movement->id_lot === (int) $line->id_lot) {
                    $originalQuantity = $originalQuantity->plus((string) $movement->quantite);
                }
            }
            if (! $quantity->isPositive() || $quantity->isGreaterThan($originalQuantity)) {
                $this->incomplete("Quantité retournée supérieure à la sortie FIFO pour le retour #{$line->id}.");
            }
            $refund = $this->convert($quantity->multipliedBy($line->prix_remboursement), $currency, $output, $date);
            $restocked = BigRational::zero();
            $recoveredCost = BigRational::zero();

            foreach ($line->mouvementsStock as $movement) {
                if ($movement->type_mouvement === 'retour') {
                    $restored = BigRational::of((string) $movement->quantite);
                    if ((int) $movement->id_lot !== (int) $line->id_lot || ! $restored->isPositive()) {
                        $this->incomplete("Mouvement de stock invalide pour le retour #{$line->id}.");
                    }
                    $restocked = $restocked->plus($restored);
                    $recoveredCost = $recoveredCost->plus($this->lotCost($movement->lot, $restored, $output, $saleDate))->simplified();
                }
            }

            if (! $restocked->isEqualTo($line->reintegre_stock ? $quantity : BigRational::zero())) {
                $this->incomplete("Réintégration du stock incohérente pour le retour #{$line->id}.");
            }

            $add($date, $line->produit, $output, $quantity->negated(), $refund->negated(), $recoveredCost->negated());
        }

        $codes = devise::query()->whereIn('id', array_keys($totals))->pluck('code', 'id');
        $format = function (array $row) use ($codes): array {
            $row['devise_code'] = $codes[$row['devise_id']];
            $row['benefice_total'] = $row['chiffre_affaires']->minus($row['cout_fifo']);
            foreach (['quantite_vendue', 'chiffre_affaires', 'cout_fifo', 'benefice_total'] as $field) {
                $row[$field] = (string) $row[$field]->toScale(8, RoundingMode::HALF_UP);
            }

            return $row;
        };

        return [
            'data' => array_values(array_map($format, $groups)),
            'totaux' => array_values(array_map($format, $totals)),
        ];
    }

    private function lotCost(?lots $lot, BigRational $quantity, int $target, string $date): BigRational
    {
        if (! $lot) {
            $this->incomplete('Lot FIFO introuvable.');
        }

        $purchase = $lot->ligneApprovisionnement;
        $lotCost = $lot->prix_unitaire_stock;
        $unitCost = $lotCost ?? $purchase?->prix_unitaire_stock;
        $currency = (int) ($lotCost !== null ? $lot->id_devise : ($purchase?->id_devise ?? $lot->id_devise));

        // A purchase unit can contain several stock units. Use its exact ratio
        // when the stored stock-unit price is the rounded form of that ratio.
        if ($purchase?->prix_unitaire !== null && (int) $purchase->id_devise === $currency) {
            $factor = BigRational::of($purchase->facteur_conversion ?? '1');
            if ($factor->isPositive()) {
                $exactCost = BigRational::of($purchase->prix_unitaire)->dividedBy($factor);
                if ($unitCost === null || $exactCost->toScale(8, RoundingMode::HALF_UP)->isEqualTo($unitCost)) {
                    $unitCost = $exactCost;
                }
            }
        }
        if ($unitCost === null) {
            $this->incomplete("Coût d’achat manquant pour le lot #{$lot->id}.");
        }

        return $this->convert($quantity->multipliedBy($unitCost), $currency, $target, $date);
    }

    private function convert(BigRational $amount, int $source, int $target, string $date): BigRational
    {
        if (! $source || ! $target) {
            $this->incomplete("Devise manquante pour une opération du $date.");
        }
        if ($source === $target || $amount->isZero()) {
            return $amount;
        }

        $key = "$source|$target|$date";
        if (! isset($this->rates[$key])) {
            // Un taux historique peut avoir été désactivé lors de son remplacement.
            $rate = fn (int $from, int $to) => taux::query()
                ->where('devise_source', $from)->where('devise_but', $to)
                ->where('date_effet', '<=', $date)->where('valeur', '>', 0)
                ->orderByDesc('date_effet')->orderByDesc('id')->first();

            $direct = $rate($source, $target);
            $inverse = $rate($target, $source);
            if ($direct && (! $inverse || [$direct->date_effet->toDateString(), $direct->id] > [$inverse->date_effet->toDateString(), $inverse->id])) {
                $this->rates[$key] = BigRational::of($direct->valeur);
            } elseif ($inverse) {
                $this->rates[$key] = BigRational::of($inverse->valeur)->reciprocal();
            } else {
                $this->incomplete("Taux de change #$source vers #$target manquant au $date.");
            }
        }

        return $amount->multipliedBy($this->rates[$key])->simplified();
    }

    private function incomplete(string $message): never
    {
        throw ValidationException::withMessages(['benefice' => $message]);
    }
}
