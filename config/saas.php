<?php

return [
    /*
     * Capacités effectives du panel admin master. Leur affectation dépend de la
     * configuration et non de comparaisons de rôles dans les contrôleurs.
     * Les opérateurs de groupe et les comptes d'école ne sont pas inclus.
     */
    'capabilities_by_role' => [
        'super_admin' => [
            'saas.reconciliation.view',
            'saas.reconciliation.propose',
            'saas.reconciliation.review',
            'saas.catalog.manage',
            'saas.groups.membership.manage',
            'saas.groups.members.manage',
            'saas.acquisition.view',
            'saas.acquisition.manage',
            'saas.acquisition.assign',
            'saas.acquisition.all',
        ],
        'sales' => [
            'saas.acquisition.view',
            'saas.acquisition.manage',
        ],
        'support' => [
            'saas.reconciliation.view',
            'saas.reconciliation.propose',
        ],
        'billing' => [
            'saas.reconciliation.view',
        ],
    ],
    'instance_kinds' => [
        'school' => 'Établissement scolaire',
        'technical' => 'Instance technique (non facturable)',
        'demonstration' => 'Environnement de démonstration',
    ],
    'adapter_keys' => [
        'laravel-v2' => 'KLASSCIv2 (moteur établissements supérieurs)',
        'fastapi-college' => 'KLASSCI Collège (moteur séparé)',
    ],
];
