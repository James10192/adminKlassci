<?php

use App\Domain\Deploiement\CataloguePermissions;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->db = DB::connection();
    expect($this->db->getDatabaseName())->toBe(':memory:');
    $this->db->statement('CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT, created_at TEXT, updated_at TEXT, UNIQUE(name,guard_name))');
    $this->db->statement("INSERT INTO permissions VALUES (7,'existant','web',NULL,NULL),(8,'nouveau','api',NULL,NULL)");
    foreach (['role_has_permissions', 'model_has_permissions'] as $pivot) {
        $this->db->statement("CREATE TABLE $pivot (permission_id INTEGER)");
        $this->db->table($pivot)->insert(['permission_id' => 7]);
    }
});

it('simule puis complète le catalogue sans toucher aux attributions ni aux autres gardes', function () {
    $catalogue = new CataloguePermissions;
    $keys = ['existant', 'nouveau'];
    $avant = $this->db->table('permissions')->get()->all();
    expect($catalogue->ajouter($this->db, $keys, true))->toBe(['nouveau']);
    expect($this->db->table('permissions')->count())->toBe(2);
    expect($catalogue->ajouter($this->db, $keys, false))->toBe(['nouveau']);
    expect($catalogue->ajouter($this->db, $keys, false))->toBe([]);
    expect($this->db->table('permissions')->whereIn('id', [7, 8])->get()->all())->toEqual($avant);
    expect($this->db->table('permissions')->count())->toBe(3);
    foreach (['role_has_permissions', 'model_has_permissions'] as $pivot) {
        expect($this->db->table($pivot)->pluck('permission_id')->all())->toBe([7]);
    }
});

it('refuse un registre incohérent avant insertion', function (array $keys) {
    expect(fn () => (new CataloguePermissions)->ajouter($this->db, $keys, false))->toThrow(RuntimeException::class);
    expect($this->db->table('permissions')->count())->toBe(2);
})->with([[[]], [['x', 'x']], [['x', ' ']]]);
