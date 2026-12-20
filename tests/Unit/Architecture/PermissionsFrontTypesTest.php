<?php

namespace Tests\Unit\Architecture;

use App\Support\Permissions\PermissionCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Le type front des permissions (resources/js/types/index.d.ts) suit le catalogue serveur : une
 * permission absente du type ne peut pas être testée par `can()` sans contournement. Le 19/12/2026,
 * 45 actions métier et 10 ressources y manquaient, dont celles des écarts logistiques (ADR 0081).
 */
class PermissionsFrontTypesTest extends TestCase
{
    public function test_chaque_permission_du_catalogue_figure_dans_le_type_front(): void
    {
        $types = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/types/index.d.ts');
        $union = fn (string $nom) => $this->membres($types, $nom);

        $this->assertSame([], array_values(array_diff(PermissionCatalog::RESOURCES, $union('Resource'))), 'Ressource absente du type Resource.');
        $this->assertSame([], array_values(array_diff(array_keys(PermissionCatalog::STANDALONE), $union('StandalonePermission'))), 'Action métier absente du type StandalonePermission.');
    }

    /** @return list<string> valeurs littérales de l'union `export type $nom = | '…' | '…';` */
    private function membres(string $source, string $nom): array
    {
        $this->assertSame(1, preg_match('/export type '.$nom.' =(.*?);/s', $source, $bloc), "Type {$nom} introuvable.");
        preg_match_all("/'([^']+)'/", (string) preg_replace('#//[^\n]*#', '', $bloc[1]), $valeurs);

        return $valeurs[1];
    }
}
