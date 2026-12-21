<?php

declare(strict_types=1);

/**
 * Connecteurs MCP personnalisés en base : création, mise à jour (clé
 * conservée), qui peut s'en servir (tout le monde, groupes actifs, droit
 * « Connecteurs — Utiliser »), suppression qui retire les jetons.
 */
final class McpConnectorModelTest extends DatabaseTestCase
{
    private function fields(array $over = []): array
    {
        return $over + [
            'name' => 'Mon CRM', 'url' => 'https://crm.test/mcp', 'auth_mode' => 'key',
            'auth_header' => 'Authorization', 'description' => 'Prospects', 'color' => '#0ea5e9',
            'audience' => 'all', 'send_instructions' => 1,
        ];
    }

    public function testCreationEtCleConservee(): void
    {
        $admin = $this->insertUser(1, 'admin');
        $id = McpConnector::create($this->fields(), [], 'cle-1', $admin);
        $row = McpConnector::find($id);
        $this->assertSame('Mon CRM', $row['name']);
        $this->assertSame('cle-1', McpConnector::secret($row));
        $this->assertStringNotContainsString('cle-1', (string)$row['secret_enc']);
        $this->assertSame(0, (int)$row['is_active']);

        McpConnector::update($id, $this->fields(['name' => 'CRM']), [], null);
        $row = McpConnector::find($id);
        $this->assertSame('CRM', $row['name']);
        $this->assertSame('cle-1', McpConnector::secret($row));

        McpConnector::update($id, $this->fields(), [], 'cle-2');
        $this->assertSame('cle-2', McpConnector::secret(McpConnector::find($id)));
        $this->assertSame('mcp:' . $id, McpConnector::provider($id));
    }

    public function testQuiPeutSenServir(): void
    {
        $admin = $this->insertUser(1, 'admin');
        $u1 = $this->insertUser(2);
        $u2 = $this->insertUser(3);
        $g  = $this->insertGroup('Commerciaux');
        $gi = $this->insertGroup('Ancien', null, false);
        $this->addMember($u1, $g);
        $this->addMember($u2, $gi);

        $tous  = McpConnector::create($this->fields(), [], 'k', $admin);
        $grp   = McpConnector::create($this->fields(['name' => 'Groupe', 'audience' => 'groups']), [$g, $gi], 'k', $admin);
        $eteint = McpConnector::create($this->fields(['name' => 'Éteint']), [], 'k', $admin);
        McpConnector::setActive($tous, true);
        McpConnector::setActive($grp, true);

        $user1 = User::findById($u1);
        $user2 = User::findById($u2);
        $this->assertSame([$grp, $tous], array_map(static fn(array $r): int => (int)$r['id'], McpConnector::forUser($user1)));
        // Membre d'un groupe désactivé seulement : pas le connecteur de groupe.
        $this->assertSame([$tous], array_map(static fn(array $r): int => (int)$r['id'], McpConnector::forUser($user2)));
        $this->assertSame([$g, $gi], McpConnector::groups($grp));
        $this->assertFalse(McpConnector::usableBy(McpConnector::find($eteint), $user1));
        // Un administrateur voit tous les connecteurs actifs, groupes ou pas.
        $this->assertSame([$grp, $tous], array_map(static fn(array $r): int => (int)$r['id'], McpConnector::forUser(User::findById($admin))));

        // Sans le droit « Connecteurs — Utiliser » : rien.
        Role::savePermissions('user', array_values(array_diff(Permissions::defaultsFor('user'), ['connectors.use'])));
        Role::forget();
        $this->assertSame([], McpConnector::forUser(User::findById($u1)));
    }

    public function testDecouverteEtModes(): void
    {
        $admin = $this->insertUser(1, 'admin');
        $id = McpConnector::create($this->fields(), [], 'k', $admin);
        McpConnector::saveDiscovery($id, [['name' => 'lire']], 'Mode d\'emploi', ['name' => 'crm'], ['lire' => 'read'], ['lire']);
        $row = McpConnector::find($id);
        $this->assertSame([['name' => 'lire']], McpConnector::tools($row));
        $this->assertSame(['lire' => 'read'], McpConnector::modes($row));
        $this->assertSame(['lire'], McpConnector::review($row));
        $this->assertSame('Mode d\'emploi', $row['instructions']);
        $this->assertNotNull($row['tools_at']);

        McpConnector::saveModes($id, ['lire' => 'off', 'inconnu' => 'magie']);
        $row = McpConnector::find($id);
        $this->assertSame(['lire' => 'off'], McpConnector::modes($row));
        $this->assertSame([], McpConnector::review($row));

        McpConnector::recordProbe($id, false, 'Clé refusée');
        $row = McpConnector::find($id);
        $this->assertSame(0, (int)$row['probe_ok']);
        $this->assertSame('Clé refusée', $row['probe_error']);
    }

    public function testSuppressionRetireLesJetons(): void
    {
        $admin = $this->insertUser(1, 'admin');
        $u = $this->insertUser(2);
        $id = McpConnector::create($this->fields(['auth_mode' => 'oauth']), [], null, $admin);
        UserDriveToken::saveConnection($u, 'rt', 'at', 3600, '', null, McpConnector::provider($id));
        UserDriveToken::saveConnection($u, 'rt', 'at', 3600, '', null, UserDriveToken::PROVIDER_GMAIL);
        McpConnector::delete($id);
        $this->assertNull(McpConnector::find($id));
        $this->assertFalse(UserDriveToken::isConnected($u, 'mcp:' . $id));
        $this->assertTrue(UserDriveToken::isConnected($u, UserDriveToken::PROVIDER_GMAIL));
    }
}
