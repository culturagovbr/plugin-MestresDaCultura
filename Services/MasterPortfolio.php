<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MapasCulturais\UserInterface;

/**
 * Portfólio e carteirinha da mestra ou do mestre, gerados pela conta dona do cadastro aprovado ou por quem controla a
 * oportunidade: o perfil público e, no portfólio, as respostas das perguntas marcadas com MARK.
 */
class MasterPortfolio
{
    // Recorte de 800x600 das fotos do trabalho, nítido no tamanho impresso.
    private const PHOTO = 'galleryFull';

    // Até quantas letras a biografia cabe no bloco de destaque.
    const SHORT_STORY = 420;

    const NETWORKS = [
        'instagram' => 'Instagram', 'facebook' => 'Facebook', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'twitter' => 'X',
        'linkedin' => 'LinkedIn', 'vimeo' => 'Vimeo', 'spotify' => 'Spotify', 'pinterest' => 'Pinterest', 'fediverso' => 'Fediverso',
    ];

    // Marca, na configuração da pergunta, do item do portfólio que ela responde.
    const MARK = 'mdcPortfolio';

    // Os títulos com que a marcação única acha as perguntas: a seção, a pergunta e, na que se repete, a de que depende.
    private const QUESTIONS = [
        'recognized' => ['Reconhecimento pela comunidade', 'Você tem reconhecimento formal pela sua comunidade como mestre/mestra?'],
        'recognizedYears' => ['Reconhecimento pela comunidade', 'Há quantos anos é reconhecido(a)?'],
        'knowledge' => ['Notório saber', 'Já foi titulado(a) ou certificado(a) com notório saber?'],
        'knowledgeText' => ['Notório saber', RecognitionStep::INSTITUTION],
        'knowledgeDate' => ['Notório saber', RecognitionStep::DATE],
        'minc' => ['Premiações', 'Você já foi premiado(a) em algum edital do Ministério da Cultura?'],
        'mincCalls' => ['Premiações', 'Em qual edital?'],
        'state' => ['Premiações', self::STATE_PRIZE],
        'stateName' => ['Premiações', 'Estado ou Distrito Federal?'],
        'stateCall' => ['Premiações', 'Qual o nome e ano do edital?', self::STATE_PRIZE],
        'city' => ['Premiações', self::CITY_PRIZE],
        'cityCall' => ['Premiações', 'Qual o nome e ano do edital?', self::CITY_PRIZE],
        'group' => ['Grupo ou coletivo cultural', 'Você pertence a algum grupo/coletivo cultural?'],
        'groupName' => ['Grupo ou coletivo cultural', 'Qual o nome do grupo/coletivo cultural?'],
        'groupYears' => ['Grupo ou coletivo cultural', 'Há quantos anos o grupo/coletivo existe?'],
        'groupPoint' => ['Grupo ou coletivo cultural', 'É um Ponto ou Pontão de Cultura?'],
        'festivity' => ['Festejo popular', 'Você organiza algum festejo popular?'],
        'festivityName' => ['Festejo popular', 'Qual o nome do festejo popular?'],
        'festivityYears' => ['Festejo popular', 'Há quantos anos você realiza o festejo?'],
        'festivityCountry' => ['Festejo popular', MasterFestivityPlace::COUNTRY],
        'festivityPlace' => ['Festejo popular', MasterFestivityPlace::PLACE],
        'festivityAbroad' => ['Festejo popular', MasterFestivityPlace::ABROAD],
    ];

    private const STATE_PRIZE = 'Você já foi premiado(a) em algum edital promovido pelo seu Estado/Distrito Federal?';

    private const CITY_PRIZE = 'Você já foi premiado(a) em algum edital promovido pelo seu Município?';

    // O aceite de cada contato do perfil, pelo título, para a marcação única.
    private const CONTACTS = [
        'emailPublico' => 'Aceito que meu e-mail fique disponível ao público',
        'telefonePublico' => 'Aceito que meu telefone fique disponível ao público',
    ];

    // O contato privado de cada contato público do perfil.
    private const PRIVATE_CONTACTS = ['emailPublico' => 'emailPrivado', 'telefonePublico' => 'telefone1'];

    function __construct(private FixedOpportunity $opportunity = new FixedOpportunity, private ProgramSeal $seal = new ProgramSeal)
    {
    }

    // A conta dona do cadastro das mestras ou quem controla a oportunidade, com o cadastro aprovado e o selo do programa.
    function canBeGeneratedBy(UserInterface $user, ?Registration $registration): bool
    {
        return $registration && !$user->is('guest')
            && ($registration->owner?->user?->id === $user->id || $registration->opportunity->canUser('@control', $user))
            && $registration->status === Registration::STATUS_APPROVED
            && $registration->opportunity->id === $this->opportunity->get()?->id
            && $this->seal->isGivenTo($registration->owner->id);
    }

    /**
     * O que identifica a pessoa, na carteirinha e na capa do portfólio; null para quem não os gera.
     *
     * @return ?array<string, mixed> name, city, since, activities, photo, number e profileUrl
     */
    function identityOf(UserInterface $user, ?Registration $registration): ?array
    {
        if (!$this->canBeGeneratedBy($user, $registration)) {
            return null;
        }

        $agent = $registration->owner;
        $profile = (new MasterProfile($this->opportunity, $this->seal))->of($agent);

        if (!$profile) {
            return null;
        }

        $app = App::i();
        $app->disableAccessControl();

        try {
            $registration->opportunity->registerRegistrationMetadata();
            $registration->registerFieldsMetadata();

            return [
                'name' => $profile['knownAs'] ?: $profile['name'],
                'city' => MasterAddress::cityOf($registration),
                'since' => $profile['since'],
                'activities' => array_slice(MasterProfile::activities(MasterProfile::actingOf($registration) ?? []), 0, MasterProfile::HEADER_ACTIVITIES),
                'photo' => $agent->avatar?->url,
                'number' => (string) $registration->number,
                'profileUrl' => $agent->singleUrl,
            ];
        } finally {
            $app->enableAccessControl();
        }
    }

    /** @return ?array<string, mixed> os dados da folha; null para quem não gera este portfólio */
    function of(UserInterface $user, ?Registration $registration): ?array
    {
        if (!$identity = $this->identityOf($user, $registration)) {
            return null;
        }

        $app = App::i();
        $agent = $registration->owner;
        $app->disableAccessControl();

        try {
            return $identity + [
                'story' => trim((string) $agent->longDescription),
                'acting' => self::actingBySegment(MasterProfile::actingOf($registration)),
                'contacts' => self::contacts($registration),
                'milestones' => self::milestones(self::answers($registration), FestivityField::festivitiesOf($agent, $registration)),
                'photos' => self::photos($agent),
                'links' => [...self::links($agent, 'videos'), ...self::links($agent, 'links')],
                'networks' => self::networks($agent),
            ];
        } finally {
            $app->enableAccessControl();
        }
    }

    /**
     * @return array<string, list<string>> o segmento e o que foi marcado dentro dele, na ordem da resposta, e depois os
     *     textos escritos; sem o "Não identificado" e sem o "Outro" geral
     */
    private static function actingBySegment(?array $acting): array
    {
        $nodes = array_column($acting['nodes'] ?? [], null, 'id');
        $segments = [];

        $root_of = function (int $id) use ($nodes): array {
            $root = $nodes[$id];

            while (isset($nodes[$root['parent'] ?? 0])) {
                $root = $nodes[$root['parent']];
            }

            return $root;
        };

        foreach ($nodes as $node) {
            $root = $root_of($node['id']);
            $segments[$root['name']] ??= [];

            if ($root['id'] !== $node['id']) {
                $segments[$root['name']][] = $node['name'];
            }
        }

        $texts = [
            ...array_map(fn ($other) => [$other['parent'] ?? null, $other['text']], $acting['others'] ?? []),
            ...array_map(fn ($entry) => [(int) substr(strtok($entry['at'], '.'), 1), $entry['text']],
                array_filter($acting['more'] ?? [], fn ($entry) => isset($entry['text']))),
        ];

        foreach ($texts as [$id, $text]) {
            if (isset($nodes[$id])) {
                $segments[$root_of($id)['name']][] = $text;
            }
        }

        return $segments;
    }

    /** @return list<array{title: string, lines: list<string>}> a trajetória: só os blocos com resposta */
    private static function milestones(array $answers, array $festivities): array
    {
        $get = fn (string $key): string => self::answer($answers, $key);
        $yes = fn (string $key): bool => $get($key) === 'Sim';
        $years = fn (string $key): int => (int) $get($key);
        $blocks = [];

        if ($yes('recognized')) {
            $blocks[] = ['title' => i::__('Reconhecimento pela comunidade'), 'lines' => [
                $years('recognizedYears') > 0
                    ? sprintf(i::__('Reconhecimento formal da comunidade há %s.'), self::years($years('recognizedYears')))
                    : i::__('Reconhecimento formal da comunidade.'),
            ]];
        }

        if ($yes('knowledge')) {
            $blocks[] = ['title' => i::__('Notório saber'), 'lines' => array_values(array_filter([
                i::__('Título ou certificado de notório saber.'), $get('knowledgeText'),
                ($date = \DateTime::createFromFormat('!Y-m-d', $get('knowledgeDate'))) ? sprintf(i::__('Em %s.'), $date->format('d/m/Y')) : '',
            ]))];
        }

        $prizes = [];

        if ($yes('minc')) {
            $calls = array_values(array_filter(array_map(fn ($call) => trim((string) $call), array_filter((array) ($answers['mincCalls'] ?? []), 'is_scalar'))));
            $prizes = array_map(fn ($call) => sprintf(i::__('%s (Ministério da Cultura)'), $call), $calls) ?: [i::__('Edital do Ministério da Cultura')];
        }

        if ($yes('state')) {
            $prizes[] = implode(' ', array_filter([$get('stateCall') ?: i::__('Edital estadual'), $get('stateName') ? "({$get('stateName')})" : '']));
        }

        if ($yes('city')) {
            $prizes[] = sprintf(i::__('%s (município)'), $get('cityCall') ?: i::__('Edital municipal'));
        }

        if ($prizes) {
            $blocks[] = ['title' => i::__('Prêmios'), 'lines' => $prizes];
        }

        if ($yes('group') && $get('groupName') !== '') {
            $blocks[] = ['title' => i::__('Grupo ou coletivo cultural'), 'lines' => array_values(array_filter([
                $get('groupName'),
                $years('groupYears') > 0 ? sprintf(i::__('Existe há %s.'), self::years($years('groupYears'))) : '',
                $yes('groupPoint') ? i::__('Ponto ou Pontão de Cultura.') : '',
            ]))];
        }

        if ($lines = self::festivities($festivities, $answers)) {
            $blocks[] = ['title' => i::__('Festejos'), 'lines' => $lines];
        }

        return $blocks;
    }

    /**
     * Os publicados no Calendário e o declarado no cadastro, uma vez só.
     *
     * @return list<string>
     */
    private static function festivities(array $published, array $answers): array
    {
        $line = fn (string $name, string $place, string $years = ''): string => $name . ($place ? " ({$place})" : '') . ($years ? ", {$years}" : '');
        $lines = array_map(fn ($festivity) => $line($festivity['name'], $festivity['place']), $published);
        $name = self::answer($answers, 'festivity') === 'Sim' ? self::answer($answers, 'festivityName') : '';

        if ($name !== '' && !in_array(self::normalize($name), array_map(fn ($festivity) => self::normalize($festivity['name']), $published), true)) {
            $years = (int) self::answer($answers, 'festivityYears');
            $lines[] = $line(
                $name,
                self::answer($answers, 'festivityPlace') ?: self::answer($answers, 'festivityAbroad'),
                $years > 0 ? sprintf(i::__('realiza há %s'), self::years($years)) : ''
            );
        }

        return $lines;
    }

    // A resposta em texto; lista e resposta vazia, ''.
    private static function answer(array $answers, string $key): string
    {
        return is_scalar($answers[$key] ?? null) ? trim((string) $answers[$key]) : '';
    }

    /** @return array<string, mixed> item do portfólio => resposta, só das perguntas marcadas que apareceram */
    private static function answers(Registration $registration): array
    {
        $answers = [];

        foreach (self::orderedFields($registration->opportunity) as $field) {
            $key = ((array) $field->config)[self::MARK] ?? null;

            if (is_string($key) && isset(self::QUESTIONS[$key]) && $registration->isFieldVisisble($field)) {
                $answers[$key] ??= ApprovedVersion::answer($registration, $field->fieldName);
            }
        }

        return $answers;
    }

    /** @return list<string> o e-mail e o telefone que a pessoa aceitou mostrar */
    private static function contacts(Registration $registration): array
    {
        $fields = self::orderedFields($registration->opportunity);
        $contacts = [];

        foreach ($fields as $field) {
            $key = ((array) $field->config)['entityField'] ?? null;
            $parent = $fields[$field->conditionalField ?? ''] ?? null;

            if (is_string($key) && isset(self::CONTACTS[$key]) && $parent?->fieldType === 'checkbox' && (((array) $parent->config)[self::MARK] ?? null) === $key
                && filter_var(ApprovedVersion::answer($registration, $parent->fieldName), FILTER_VALIDATE_BOOLEAN) && $registration->isFieldVisisble($field)) {
                $contacts[] = trim((string) $registration->{$field->fieldName});
            }
        }

        return array_values(array_unique(array_filter($contacts)));
    }

    /**
     * Marca as perguntas do portfólio achadas pelos títulos de hoje; as já marcadas ficam como estão.
     *
     * @return list<string> os itens que não foram achados
     */
    static function markTheQuestions(Opportunity $opportunity): array
    {
        $fields = self::orderedFields($opportunity);
        $titles = array_map(fn ($field) => self::normalize($field->title), $fields);
        $marks = [];
        $section = '';
        $step = null;

        foreach ($fields as $field) {
            // Cada etapa começa sem seção.
            if ($field->step?->id !== $step) {
                $step = $field->step?->id;
                $section = '';
            }

            if ($field->fieldType === 'section') {
                $section = self::normalize($field->title);
                continue;
            }

            foreach (self::QUESTIONS as $key => $question) {
                $parent = isset($question[2]) ? self::normalize($question[2]) : null;

                if ($section === self::normalize($question[0]) && $titles[$field->fieldName] === self::normalize($question[1])
                    && ($parent === null || ($titles[$field->conditionalField] ?? null) === $parent)) {
                    $marks[$key] ??= $field;
                }
            }

            foreach (self::CONTACTS as $key => $acceptance) {
                if ($field->fieldType === 'checkbox' && $titles[$field->fieldName] === self::normalize($acceptance)) {
                    $marks[$key] ??= $field;
                }
            }
        }

        $marked = array_filter(array_map(fn ($field) => ((array) $field->config)[self::MARK] ?? null, $fields), 'is_string');
        $written = [];

        foreach ($marks as $key => $field) {
            if (!in_array($key, $marked, true) && !isset(((array) $field->config)[self::MARK])) {
                App::i()->conn->executeStatement(
                    'UPDATE registration_field_configuration SET config = :config WHERE id = :id',
                    ['id' => $field->id, 'config' => json_encode([...(array) $field->config, self::MARK => $key])]
                );
                $written[] = $key;
            }
        }

        return array_values(array_diff([...array_keys(self::QUESTIONS), ...array_keys(self::CONTACTS)], $written, $marked));
    }

    /**
     * Põe o contato privado antes do aceite do público, trocando só a ordem entre eles.
     *
     * @return list<string> os contatos não reordenados: sem um dos campos, em etapas diferentes ou com outro item no meio
     */
    static function putThePrivateContactsFirst(Opportunity $opportunity): array
    {
        $missing = [];

        foreach (self::PRIVATE_CONTACTS as $key => $privateKey) {
            $fields = self::orderedFields($opportunity);
            $find = fn (string $type, string $entry, string $value) => current(array_filter($fields, fn ($field) => $field->fieldType === $type && (((array) $field->config)[$entry] ?? null) === $value)) ?: null;
            [$consent, $public, $private] = [$find('checkbox', self::MARK, $key), $find('agent-owner-field', 'entityField', $key), $find('agent-owner-field', 'entityField', $privateKey)];

            if (!$consent || !$private || $consent->step?->id !== $private->step?->id) {
                $missing[] = $key;
                continue;
            }

            if ($private->displayOrder < $consent->displayOrder) {
                continue;
            }

            $moved = array_filter([$private, $consent, $public]);
            $orders = array_map(fn ($field) => $field->displayOrder, $moved);
            sort($orders);

            // Só move um bloco seguido, sem outro campo ou anexo da etapa no meio.
            $between = array_filter(
                [...$opportunity->registrationFieldConfigurations, ...$opportunity->registrationFileConfigurations],
                fn ($item) => $item->step?->id === $consent->step?->id && !in_array($item, $moved, true)
                    && $item->displayOrder >= $orders[0] && $item->displayOrder <= end($orders)
            );

            if ($between || $public?->step?->id !== $consent->step?->id || count(array_unique($orders)) !== count($orders)) {
                $missing[] = $key;
                continue;
            }

            foreach (array_values($moved) as $position => $field) {
                $field->displayOrder = $orders[$position];
                App::i()->conn->executeStatement(
                    'UPDATE registration_field_configuration SET display_order = :order WHERE id = :id',
                    ['id' => $field->id, 'order' => $orders[$position]]
                );
            }
        }

        return $missing;
    }

    /** @return array<string, RegistrationFieldConfiguration> nome do campo => campo, na ordem do formulário */
    private static function orderedFields(Opportunity $opportunity): array
    {
        $fields = $opportunity->registrationFieldConfigurations;
        usort($fields, fn ($a, $b) => [$a->step?->displayOrder, $a->displayOrder] <=> [$b->step?->displayOrder, $b->displayOrder]);

        return array_combine(array_map(fn ($field) => $field->fieldName, $fields), $fields);
    }

    /** @return list<array{url: string, caption: string}> as fotos do trabalho, da galeria do perfil */
    private static function photos(Agent $agent): array
    {
        $photos = [];

        foreach (App::i()->repo('AgentFile')->findBy(['owner' => $agent, 'group' => 'gallery', 'parent' => null], ['id' => 'ASC']) as $file) {
            if ($url = $file->transform(self::PHOTO)?->url) {
                $photos[] = ['url' => $url, 'caption' => trim((string) $file->description)];
            }
        }

        return $photos;
    }

    /** @return list<array{title: string, url: string}> */
    private static function links(Agent $agent, string $group): array
    {
        $links = [];

        foreach ($agent->getMetaLists($group) as $item) {
            $url = trim((string) $item->value);

            if (preg_match('#^https?://#i', $url)) {
                $links[] = ['title' => trim((string) $item->title), 'url' => $url];
            }
        }

        return $links;
    }

    /** @return array<string, string> rede => conta */
    private static function networks(Agent $agent): array
    {
        $networks = [];

        foreach (self::NETWORKS as $key => $label) {
            if ($account = trim((string) $agent->$key)) {
                $networks[$label] = $account;
            }
        }

        return $networks;
    }

    private static function years(int $years): string
    {
        return $years === 1 ? i::__('1 ano') : sprintf(i::__('%d anos'), $years);
    }

    private static function normalize(?string $title): string
    {
        return mb_strtolower(trim((string) $title, " :\t\n"));
    }
}
