<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Subsection extends Model
{
    use HasFactory;

    protected $fillable = [
        'section_id',
        'title',
        'type',
        'content',
        'image',
        'link',
        'order',
        'date',
        'prix',
        'publish_at',
    ];

    protected $touches = ['section'];

    protected static function booted()
    {
        static::saving(function (self $subsection) {
            $subsection->link = self::normalizeResourceLink(
                $subsection->link,
                $subsection->type ?? 'classique'
            );
        });
    }

    /**
     * Nettoie un lien de ressource et rejette toute valeur factice ("null", "undefined",
     * lien sur un type non-"ressource", ou chaîne qui n'est pas une URL HTTP/HTTPS).
     */
    public static function normalizeResourceLink($link, ?string $type = 'ressource'): ?string
    {
        if ($type !== null && $type !== 'ressource') {
            return null;
        }

        if (! is_string($link)) {
            return null;
        }

        $trimmed = trim($link);
        if ($trimmed === '' || in_array(strtolower($trimmed), ['null', 'undefined'], true)) {
            return null;
        }

        if (! preg_match('/^https?:\/\//i', $trimmed)) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Indique si cette sous-section doit réellement être délivrée par email comme
     * ressource numérique de la bibliothèque (jamais pour un article de la Boutique).
     */
    public function isDeliverableLibraryResource(?string $itemFrom = null): bool
    {
        $normalizedFrom = strtolower(trim((string) $itemFrom));
        if ($normalizedFrom === 'boutique') {
            return false;
        }

        if ($normalizedFrom === '') {
            $pageSlug = strtolower(trim((string) optional(optional($this->section)->page)->slug));
            if ($pageSlug === 'boutique') {
                return false;
            }
        }

        return $this->type === 'ressource'
            && self::normalizeResourceLink($this->link, $this->type) !== null;
    }

    public function section()
    {
        return $this->belongsTo(Section::class);
    }
}
