<?php

use App\Modules\Identity\Rbac\PermissionMatrix;

// BR-PER-03, AC-TEN-12-01: business-rules.md 3.2 is the source of truth and config/rbac.php must say the same, cell by cell.
// The test reads the table of the document (mounted read only at /var/www/docs) and compares permission, phase and the grant of
// each of the five roles, including the scope (all, own, portal) and the grants that only start in a later phase.

/** @return array<string, array{phase: string, cells: list<string|array{0: string, 1: string}|null>}> */
function matrixOfTheDocument(): array
{
    $path = dirname(base_path()).'/docs/product/business-rules.md';
    expect(is_file($path))->toBeTrue("the document is not mounted at $path");

    $text = (string) file_get_contents($path);
    $section = explode('**Observações da matriz', explode('### 3.2 Matriz permissão × papel', $text, 2)[1], 2)[0];

    $rows = [];
    foreach (explode("\n", $section) as $line) {
        if (preg_match('/^\| `([a-z_.]+)`/', $line, $code) !== 1) {
            continue;
        }

        $cells = array_map('trim', explode('|', trim($line, '| ')));
        preg_match('/^(F\d)/', $cells[2], $phase);
        $rows[$code[1]] = ['phase' => $phase[1], 'cells' => array_map('cellOfTheDocument', array_slice($cells, 3, 5))];
    }

    return $rows;
}

/** "✔", "✔ (próprias)", "✔ (portal)", "✔", "-" in the vocabulary of config/rbac.php: null, a scope, or [scope, phase]. */
function cellOfTheDocument(string $cell): string|array|null
{
    if (! str_contains($cell, '✔')) {
        return null;
    }

    $scope = match (true) {
        str_contains($cell, 'portal') => 'portal',
        str_contains($cell, 'próprias'), str_contains($cell, 'próprio') => 'own',
        default => 'all',
    };

    return preg_match('/\((F\d)\)/', $cell, $phase) === 1 ? [$scope, $phase[1]] : $scope;
}

test('BR-PER-03: every permission, its phase and the grant of each role in config/rbac.php are the ones of business-rules.md 3.2', function (): void {
    $document = matrixOfTheDocument();

    expect(array_keys($document))->toEqualCanonicalizing(PermissionMatrix::codes())->and($document)->toHaveCount(48);

    $roles = PermissionMatrix::roles();
    foreach (config('rbac.permissions') as $code => [, $phase, $cells]) {
        expect($phase)->toBe($document[$code]['phase'], "phase of $code");

        foreach ($roles as $index => $role) {
            expect($cells[$index])->toBe($document[$code]['cells'][$index], "$code for $role");
        }
    }
});

test('the parser of the table is not vacuous: it sees the scopes, the grants of a later phase and the roles without a grant', function (): void {
    $document = matrixOfTheDocument();

    expect($document['work_orders.view']['cells'])->toBe(['all', 'all', 'all', 'own', null])
        ->and($document['finance.view']['cells'])->toBe(['all', 'all', ['all', 'F5'], null, null])
        ->and($document['quotes.view']['cells'])->toBe(['all', 'all', ['all', 'F5'], null, 'portal'])
        ->and($document['users.manage']['cells'])->toBe(['all', 'all', null, null, null])
        ->and($document['customers.view']['cells'])->toBe(['all', 'all', 'all', null, null]);
});
