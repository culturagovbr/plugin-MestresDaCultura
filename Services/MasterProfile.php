<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;

/**
 * Perfil público do mestre aprovado, sobre a página de agente do core: o que vem da inscrição aprovada (atuação,
 * cidade) e do selo (o nome, desde quando integra a Rede, o certificado).
 */
class MasterProfile
{
    // Quantas atividades o cabeçalho do perfil e os cartões da vitrine (MasterShowcase) citam.
    const HEADER_ACTIVITIES = 3;

    function __construct(private FixedOpportunity $opportunity, private ProgramSeal $seal)
    {
    }

    /**
     * @return ?array{name: string, knownAs: string, activities: string[], city: string, since: string, sealName: string, certificateUrl: string, actingHtml: string}
     */
    // O cadastro da mestra no ar: o aprovado ou, devolvido de uma atualização, o enviado com a versão aprovada.
    static function publicRegistrationOf(Agent $agent, Opportunity $opportunity): ?Registration
    {
        $repo = App::i()->repo('Registration');
        $registration = $repo->findOneBy(['opportunity' => $opportunity, 'owner' => $agent, 'status' => Registration::STATUS_APPROVED])
            ?? $repo->findOneBy(['opportunity' => $opportunity, 'owner' => $agent, 'status' => Registration::STATUS_SENT]);

        return $registration && ApprovedVersion::isPublic($registration) ? $registration : null;
    }

    function of(Agent $agent): ?array
    {
        // Só segue a página de quem tem o selo; sem selo, não registra erro.
        if (!$agent->id || !$this->seal->isGivenTo($agent->id)) {
            return null;
        }

        $relation = $this->seal->relationOfAgent($agent);
        $opportunity = $this->opportunity->get();

        if (!$relation || !$opportunity) {
            return null;
        }

        $app = App::i();
        $registration = self::publicRegistrationOf($agent, $opportunity);

        // Lê da inscrição privada só os dados do perfil; o nome artístico é a cópia moderada (MasterPublicData).
        $app->disableAccessControl();

        try {
            // Registra os campos do formulário como metadados da inscrição.
            $opportunity->registerRegistrationMetadata();
            $acting = $registration ? self::actingOf($registration) : null;
            $city = $registration ? MasterAddress::cityOf($registration) : '';
            $knownAs = (string) $agent->{MasterPublicData::KNOWN_AS};
            $festivities = FestivityField::festivitiesOf($agent, $registration);
        } finally {
            $app->enableAccessControl();
        }

        return [
            'name' => (string) $agent->name,
            'knownAs' => $knownAs,
            'activities' => $acting ? array_slice(self::activities($acting), 0, self::HEADER_ACTIVITIES) : [],
            'city' => $city,
            'since' => $relation->createTimestamp->format('d/m/Y'),
            'sealName' => (string) $relation->seal->name,
            'certificateUrl' => $relation->singleUrl,
            // A atuação sem os textos de "Outro".
            'actingHtml' => $acting ? ActingField::toHtml(['nodes' => $acting['nodes'] ?? [], 'others' => []]) : '',
            // O festejo que ela escolheu no cadastro e os que a marcaram, só os publicados.
            'festivities' => $festivities,
        ];
    }

    /**
     * As atividades mais específicas marcadas, as que não têm nada marcado abaixo ("Bilros", "Coco"), na ordem da
     * resposta.
     *
     * @param array{nodes?: array<array{id: int, parent: ?int, name: string}>} $acting
     * @return string[]
     */
    static function activities(array $acting): array
    {
        $nodes = $acting['nodes'] ?? [];
        $parents = array_flip(array_filter(array_column($nodes, 'parent'), fn ($parent) => $parent !== null));

        return array_values(array_map(
            fn ($node) => $node['name'],
            array_filter($nodes, fn ($node) => !isset($parents[$node['id']]))
        ));
    }

    // A atuação aprovada do cadastro; pede o controle de acesso desligado e os metadados registrados.
    static function actingOf(Registration $registration): ?array
    {
        foreach (ActingField::fieldsOf($registration) as $field) {
            // Lido pela definição do campo já vem decodificado; cru, vem em JSON.
            $raw = ApprovedVersion::answer($registration, $field->fieldName);
            $value = is_array($raw) ? $raw : ActingField::unserialize($raw);

            if ($value) {
                return $value;
            }
        }

        return null;
    }

    // O nome artístico enviado: a resposta do campo ou, sem ela, a cópia do perfil feita no envio.
    static function knownAsOf(Registration $registration): string
    {
        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if ($field->fieldType === 'agent-owner-field' && ($field->config['entityField'] ?? null) === 'nomeSocial') {
                $answer = $registration->{$field->fieldName};

                if ($answer && is_string($answer)) {
                    return $answer;
                }
            }
        }

        return (string) ($registration->agentsData['owner']['nomeSocial'] ?? '');
    }
}
