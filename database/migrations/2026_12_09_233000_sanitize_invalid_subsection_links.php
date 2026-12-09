<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Nettoie en base les sous-sections polluées par FormData ("null", "undefined", chaînes non-URL
     * ou liens résiduels sur des sous-sections dont le type n'est pas "ressource").
     */
    public function up()
    {
        DB::table('subsections')
            ->whereNotNull('link')
            ->where(function ($query) {
                $query->where('type', '!=', 'ressource')
                    ->orWhereIn('link', ['', 'null', 'NULL', 'undefined'])
                    ->orWhere(function ($q) {
                        $q->where('link', 'not like', 'http://%')
                            ->where('link', 'not like', 'https://%');
                    });
            })
            ->update(['link' => null]);
    }

    /**
     * Reverse the migrations.
     */
    public function down()
    {
        // Nettoyage de données corrompues irréversible par nature (aucune modification de schéma).
    }
};
