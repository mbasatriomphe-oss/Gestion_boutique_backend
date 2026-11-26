<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecuDette extends Model
{
    public const LEGACY_DESCRIPTION = 'Paiement (complément) de la vente #';

    protected $table = 'recus_dettes';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'vente_id', 'encaisseur_type', 'encaisseur_id', 'details'];
    protected $casts = ['details' => 'array', 'annule_le' => 'datetime'];

    public function document(): array
    {
        return $this->details + [
            'numero' => 'RD-' . strtoupper($this->id),
            'date' => $this->created_at->toISOString(),
            'annule_le' => $this->annule_le?->toISOString(),
        ];
    }

    public static function legacyDetails(transactions_caisses $entry): array
    {
        $client = $entry->vente?->client;
        $actor = $entry->creator;

        return [
            'numero' => 'RD-C' . $entry->id,
            'date' => $entry->created_at?->toISOString(),
            'vente' => $entry->vente?->code ?? $entry->reference_id,
            'client' => trim(implode(' ', array_filter([$client?->nom, $client?->post_nom, $client?->prenom]))),
            'encaisseur' => trim(implode(' ', array_filter([$actor?->nom, $actor?->prenom]))),
            'paiements' => [[
                'id' => $entry->id,
                'montant' => $entry->montant,
                'devise' => $entry->caisse?->devise?->code,
            ]],
        ];
    }
}
