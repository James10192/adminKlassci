<div class="space-y-4">
    <dl class="grid gap-4 md:grid-cols-2">
        @foreach (['school'=>'Établissement / activité','name'=>'Contact','email'=>'E-mail','role'=>'Fonction','size'=>'Effectif','needs'=>'Besoins','locale'=>'Langue'] as $key=>$label)
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                <dd class="mt-1 break-all font-medium">{{ is_array($details[$key] ?? null) ? implode(', ', $details[$key]) : ($details[$key] ?? '—') }}</dd>
            </div>
        @endforeach
    </dl>
    <div>
        <h3 class="font-semibold">Historique des décisions (50 dernières)</h3>
        <div class="mt-3 space-y-2">
        @forelse ($events as $event)
            <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
                {{ $event->created_at }} · {{ $event->action === 'assigned' ? 'Attribution' : 'Étape modifiée' }} · opérateur #{{ $event->actor_id }}
                <div>{{ \App\Services\Saas\AcquisitionWorkflow::LABELS[$event->previous_status] ?? $event->previous_status }} → {{ \App\Services\Saas\AcquisitionWorkflow::LABELS[$event->next_status] ?? $event->next_status }}</div>
                @if ($event->action === 'assigned') <div>Responsable #{{ $event->previous_owner ?? '—' }} → #{{ $event->next_owner }}</div> @endif
            </div>
        @empty
            <p class="text-sm text-gray-500">Aucune décision enregistrée.</p>
        @endforelse
        </div>
    </div>
    <div>
        <h3 class="font-semibold">Historique des démonstrations (heure Abidjan)</h3>
        <div class="mt-3 space-y-2">
            @forelse ($demoEvents as $event)
                <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
                    {{ ['booked'=>'Planifiée','cancelled'=>'Annulée','completed'=>'Effectuée','no_show'=>'Absent'][$event->action] ?? $event->action }} · {{ \Carbon\CarbonImmutable::parse($event->starts_at,'UTC')->setTimezone('Africa/Abidjan')->format('d/m/Y H:i') }}
                </div>
            @empty
                <p class="text-sm text-gray-500">Aucune démonstration enregistrée.</p>
            @endforelse
        </div>
    </div>
    <div>
        <h3 class="font-semibold">Notifications transactionnelles</h3>
        <p class="text-sm text-gray-500">Soumis à MailPulse ne signifie pas délivré au destinataire.</p>
        <div class="mt-3 space-y-2">
            @forelse ($notifications as $notice)
                <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
                    {{ ['invitation'=>'Invitation à réserver','requested'=>'Accusé de réception','booked'=>'Confirmation','reminder'=>'Rappel','cancelled'=>'Annulation','no_show'=>'Reprogrammation'][$notice->kind] ?? $notice->kind }} · {{ ['pending'=>'En attente','submitted'=>'Soumis à MailPulse','skipped'=>'Obsolète ou non autorisé','failed'=>'Échec','expired'=>'Expiré'][$notice->state] ?? $notice->state }} · {{ $notice->attempts }} tentative(s)
                    @if ($notice->delivery_status)<div>{{ \App\Services\Saas\AcquisitionDelivery::LABELS[$notice->delivery_status] ?? 'État inconnu' }}</div>@endif
                    @if ($notice->tracking_error)<div class="text-sm text-gray-500">Vérification indisponible ou terminée — contacter l'équipe si nécessaire.</div>@endif
                    @if ($notice->last_checked_at)<div class="text-sm text-gray-500">Dernière vérification (UTC) : {{ $notice->last_checked_at }}</div>@endif
                </div>
            @empty
                <p class="text-sm text-gray-500">Aucune notification enregistrée.</p>
            @endforelse
        </div>
    </div>
    @if ($pilot ?? null)
    <div>
        <h3 class="font-semibold">Pilote commercial</h3>
        <p>{{ \App\Services\Saas\PilotWorkflow::LABELS[$pilot['state']] }}</p>
        <p>{{ $pilot['scope'] }}</p>
        <p>{{ \App\Services\Saas\PilotWorkflow::METRICS[$pilot['metric']] }} : cible {{ $pilot['target'] }}</p>
        @if ($pilot['starts_on']) <p>Du {{ $pilot['starts_on'] }} au {{ $pilot['ends_on'] }} (Abidjan)</p>@endif
        <div class="mt-3 space-y-2">
            @foreach ($pilot['events'] as $event)
                <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
                    {{ $event->created_at }} · {{ ['proposed'=>'Proposé','approved'=>'Approuvé','started'=>'Démarré','checkpoint'=>'Bilan','accepted'=>'Intérêt confirmé','declined'=>'Non retenu'][$event->action] ?? $event->action }}
                    @if ($event->checkpoint) · {{ strtoupper($event->checkpoint) }} · {{ $event->observed }} / {{ $pilot['target'] }} · {{ \App\Services\Saas\PilotWorkflow::ASSESSMENTS[$event->assessment] }} @endif
                </div>
            @endforeach
        </div>
    </div>
    @endif
</div>
