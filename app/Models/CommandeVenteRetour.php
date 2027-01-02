<?php

namespace App\Models;

use App\Enums\MotifRetourCommande;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un retour de livraison déclaré sur une vente standard avant tout encaissement — le client a
 * refusé tout ou partie de la marchandise (cf. CommandeVenteRetourService). Un même CommandeVente
 * peut en porter plusieurs, jusqu'à épuisement des quantités chargées.
 *
 * ADR 0082 : la déclaration ajuste la facture sans toucher au stock ; le retour attend sa
 * réception à l'agence (cf. Ventes\ReceptionRetourVenteService), qui fait entrer la seule part
 * saine. Le suivi commercial (restée chez le client, refus annulé, mise de côté) est indépendant
 * de la réception et de la clôture de la commande.
 */
class CommandeVenteRetour extends Model
{
    use HasUlids;

    /** Retour de livraison avant encaissement (cf. CommandeVenteRetourService). */
    public const NATURE_RETOUR_LIVRAISON = 'retour_livraison';

    /**
     * Quantité retirée par une régularisation après encaissement (ADR 0043) : mêmes effets sur la
     * quantité livrée, le stock et la comptabilité, mais ce n'est pas un retour de marchandise.
     */
    public const NATURE_REGULARISATION = 'regularisation';

    /** Déclaré, marchandise pas encore constatée à l'agence : bloque le véhicule (ADR 0082). */
    public const RECEPTION_EN_ATTENTE = 'en_attente_reception';

    /** Réception faite (définitive) ; valeur par défaut des régularisations et des anciens retours. */
    public const RECEPTION_FAITE = 'receptionne';

    public const SUIVI_A_SUIVRE = 'a_suivre';

    public const SUIVI_TRAITE = 'traite';

    protected $table = 'commande_vente_retours';

    protected $fillable = [
        'organization_id',
        'commande_vente_id',
        'nature',
        'motif',
        'commentaire',
        'quantite_totale',
        'montant_retourne',
        'retour_total',
        'statut_reception',
        'receptionne_at',
        'receptionne_par_id',
        'livreur_id',
        'commentaire_reception',
        'derogation_meme_auteur',
        'suivi_commercial',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'motif' => MotifRetourCommande::class,
            'quantite_totale' => 'integer',
            'montant_retourne' => 'decimal:2',
            'retour_total' => 'boolean',
            'receptionne_at' => 'datetime',
            'derogation_meme_auteur' => 'boolean',
        ];
    }

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeVente::class, 'commande_vente_id');
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(CommandeVenteRetourLigne::class, 'commande_vente_retour_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receptionnePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receptionne_par_id');
    }

    public function livreur(): BelongsTo
    {
        return $this->belongsTo(Livreur::class, 'livreur_id');
    }

    public function estEnAttenteReception(): bool
    {
        return $this->statut_reception === self::RECEPTION_EN_ATTENTE;
    }
}
