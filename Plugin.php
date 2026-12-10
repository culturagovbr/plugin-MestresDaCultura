<?php

namespace MDC;

use MapasCulturais\App;
use MapasCulturais\Definitions\FileGroup;
use MapasCulturais\Definitions\RegistrationFieldType;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\Space;
use MapasCulturais\i;

// O autoloader tem mapa plano e registra temas antes de plugins: repetir `MestresDaCultura` faria
// o plugin ser ignorado sem erro, e nenhuma classe ou subpasta pode conter `MDC` no nome.
class Plugin extends \MapasCulturais\Plugin
{
    /** Povos e comunidades da planilha do programa que a lista do core não tem. */
    const TRADITIONAL_COMMUNITIES = ['Castanheiras', 'Isqueiros', 'Piaçaveiros', 'Seringueiros'];

    /** Telas do painel que o subsite não usa: não abrem para ninguém, nem para o saasSuperAdmin. */
    const UNUSED_PANEL_SCREENS = ['spaces', 'apps', 'my-app', 'validations', 'accountability'];

    private ?Services\FixedOpportunity $fixedOpportunity = null;

    private ?Services\FestivityOpportunity $festivityOpportunity = null;

    private ?Services\ProgramOpportunities $programOpportunities = null;

    private ?Services\ProgramSeal $programSeal = null;

    private ?Services\FestivitySeal $festivitySeal = null;

    function register()
    {
        $app = App::i();

        // Ids das oportunidades e dos selos, do ambiente e sem padrão; valem também nos jobs da linha de comando.
        $app->config[Services\FixedOpportunity::CONFIG_KEY] ??= env('MDC_OPPORTUNITY_ID');
        $app->config[Services\FestivityOpportunity::CONFIG_KEY] ??= env('MDC_FESTIVITY_OPPORTUNITY_ID');
        $app->config[Services\ProgramSeal::CONFIG_KEY] ??= env('MDC_SEAL_ID');
        $app->config[Services\FestivitySeal::CONFIG_KEY] ??= env('MDC_FESTIVITY_SEAL_ID');

        if (static::isOn()) {
            $this->registerTheProgram();
        }
    }

    // O plugin liga no subsite dos Mestres e na linha de comando (db-updates, jobs e rotinas).
    static function isOn(): bool
    {
        return self::inTheSubsite() || static::onTheCommandLine();
    }

    // O tema do subsite da requisição é o dos Mestres, também nas telas embutidas, que trocam a view.
    static function inTheSubsite(): bool
    {
        $app = App::i();

        return is_a(($app->subsite?->namespace ?? $app->config['themes.active']) . '\Theme', \MestresDaCultura\Theme::class, true);
    }

    protected static function onTheCommandLine(): bool
    {
        return PHP_SAPI === 'cli';
    }

    // Controller, tipos de campo, jobs, metadados e grupos de arquivo do programa.
    private function registerTheProgram(): void
    {
        $app = App::i();

        $app->registerController('mdc', Controller::class);
        foreach ([...Services\OwnFields::TYPES, Services\FestivityField::class] as $type) {
            $app->registerRegistrationFieldType(new RegistrationFieldType($type::definition()));
        }
        $app->registerJobType(new Jobs\ReleaseStaleDrafts(Jobs\ReleaseStaleDrafts::SLUG));
        $app->registerJobType(new Jobs\RefreshTreeCopies(Jobs\RefreshTreeCopies::SLUG));
        $this->registerModerationQueueOptions();

        foreach (Services\ApprovedUpdate::metadata() as $key => $definition) {
            $this->registerEvauationMethodConfigurationMetadata($key, $definition);
        }

        // Públicos, para a busca de Mestras e Mestres (ver Services\MasterPublicData).
        foreach (Services\MasterPublicData::metadata() as $key => $definition) {
            $this->registerAgentMetadata($key, $definition);
        }

        // O festejo é um Evento do core (ver Services\FestivityFields).
        $eventMetadata = Services\FestivityFields::definitions() + Services\FestivityPublication::eventMetadata() + Services\FestivityFiles::eventMetadata()
            + Services\FestivityAgenda::eventMetadata();
        foreach ($eventMetadata as $key => $definition) {
            $this->registerEventMetadata($key, $definition);
        }

        foreach (Services\FestivityPublication::registrationMetadata() + Services\ApprovedVersion::metadata() + Services\ApprovedUpdate::registrationMetadata() + Services\ApprovedUpdateCopy::registrationMetadata() + Services\Moderation::metadata() as $key => $definition) {
            $this->registerRegistrationMetadata($key, $definition);
        }

        foreach (Services\FestivityFiles::opportunityMetadata() as $key => $definition) {
            $this->registerOpportunityMetadata($key, $definition);
        }
        foreach (Services\FestivityPhotosField::fileGroups() as $group) {
            $app->registerFileGroup('registration', $group);
        }
        $app->registerFileGroup('event', new FileGroup(Services\FestivityFields::LAW_FILE, ['^application/pdf$', '^image/(jpeg|png)$'], i::__('Envie a lei em PDF ou em imagem (JPG ou PNG).'), true));
    }

    // Opções da devolução dos rascunhos de moderação (ver Services\ModerationQueue).
    private function registerModerationQueueOptions(): void
    {
        [$min, $max] = Services\ModerationQueue::STALE_DAYS_RANGE;

        $this->registerEvauationMethodConfigurationMetadata(Services\ModerationQueue::RELEASE_DISABLED, [
            'label' => i::__('Devolver à fila os rascunhos de moderadores desabilitados'),
            'type' => 'boolean',
            'default' => true,
        ]);

        $this->registerEvauationMethodConfigurationMetadata(Services\ModerationQueue::RELEASE_STALE, [
            'label' => i::__('Devolver à fila os rascunhos parados'),
            'type' => 'boolean',
            'default' => true,
        ]);

        $this->registerEvauationMethodConfigurationMetadata(Services\ModerationQueue::STALE_DAYS, [
            'label' => i::__('Dias sem alteração para o rascunho voltar à fila'),
            'type' => 'integer',
            'default' => Services\ModerationQueue::DEFAULT_STALE_DAYS,
            'validations' => [
                "v::intVal()->between({$min}, {$max})" => sprintf(i::__('Informe uma quantidade de dias entre %d e %d.'), $min, $max),
            ],
        ]);
    }

    /** As opções de "não" (não pertence, não informado) ficam no topo; o resto, em ordem alfabética. */
    static function withTraditionalCommunities(array $options): array
    {
        $options += array_combine(self::TRADITIONAL_COMMUNITIES, self::TRADITIONAL_COMMUNITIES);
        $isNo = fn ($key) => $key === '' || str_starts_with(Services\TreeText::comparable($key), 'nao ');
        $first = array_filter($options, $isNo, ARRAY_FILTER_USE_KEY);
        $rest = array_diff_key($options, $first);
        uksort($rest, fn ($a, $b) => strcmp(Services\TreeText::comparable($a), Services\TreeText::comparable($b)));

        return $first + $rest;
    }

    // No subsite dos Mestres e na linha de comando, todos os ganchos; fora, só o tipo do nó da árvore no banco e a
    // volta ao subsite.
    function _init()
    {
        Hooks\Tree::registerTreeNodeObjectType();
        Hooks\SubsiteIsolation::keepTheProgramOnItsSite($this);

        if (static::isOn()) {
            $this->hookTheProgram();
        }

        // Na linha de comando e na tela embutida do subsite dos Mestres, liga os ganchos do tema.
        if (static::onTheCommandLine() || (self::inTheSubsite() && !self::isTheme())) {
            \MestresDaCultura\Theme::hookTheProgram($this);
        }
    }

    private function hookTheProgram(): void
    {
        Hooks\Tree::register($this);
        Hooks\RegistrationForm::register($this);
        Hooks\Management::register($this);
        Hooks\SubsiteIsolation::register($this);
        Hooks\FixedOpportunityLock::register($this);
        Hooks\ProgramForm::register($this);
        Hooks\Masters::register($this);
        Hooks\Moderation::register($this);
        Hooks\Festivities::register($this);
        Hooks\FestivityGallery::register($this);
        $this->speakOfCadastro();
        $this->nameTheTabs();
        $this->sendTheNetworkMails();
        Hooks\Approval::register($this);
    }

    // Registra os modelos do programa e troca os e-mails de cadastro iniciado e enviado do core pelos da oportunidade
    // da inscrição (ver Services\ProgramMails).
    private function sendTheNetworkMails(): void
    {
        $app = App::i();
        $program = $this->programOpportunities();
        $mails = new Services\ProgramMails($program);
        Services\ProgramMails::register();

        $app->hook('sendMailNotification.<<registrationStart:beforeEnqueue|registrationSend>>', function ($registration, &$template) use ($program, $mails) {
            if (isset(Services\ProgramMails::REPLACES[$template]) && $program->includes($registration)) {
                $template = $mails->template($registration, Services\ProgramMails::REPLACES[$template]);
            }
        });
    }

    // No subsite dos Mestres, as telas sem título próprio ganham o título da aba (Services\PageTitles).
    private function nameTheTabs(): void
    {
        $program = $this->programOpportunities();

        App::i()->hook('mapasculturais.getTitle', function (&$title) use ($program) {
            /** @var \MapasCulturais\Theme $this */
            $controller = $this->controller ?? null;

            if (!Plugin::isTheme() || !$controller) {
                return;
            }

            $entity = $controller->id === 'registration' ? $controller->requestedEntity : null;
            $festivity = $entity instanceof Registration && $program->isFestivityOpportunity($entity->opportunity);

            if ($named = Services\PageTitles::of((string) $controller->id, (string) $controller->action, (array) $controller->data, $festivity)) {
                $title = $named;
            }
        });
    }

    // Aplica o vocabulário do programa no subsite dos Mestres, em app.init:after (ver Services\ProgramVocabulary).
    private function speakOfCadastro(): void
    {
        $app = App::i();

        $app->hook('app.init:after', function () use ($app) {
            if (!Plugin::isTheme()) {
                return;
            }

            Services\ProgramVocabulary::apply(Services\ProgramVocabulary::FESTIVITY_PHRASES + Services\ProgramVocabulary::LOGIN_PHRASES);

            if (Services\ProgramVocabulary::appliesTo($app->user)) {
                Services\ProgramVocabulary::apply();
            }
        });
    }


    static function isTheOnlyRegistrationOfTheUser(Registration $registration): bool
    {
        // Alterar uma inscrição existente não é criar uma segunda.
        if ($registration->id) {
            return true;
        }

        $fixedOpportunity = new Services\FixedOpportunity;
        $fixed = $fixedOpportunity->get();

        if (!$fixed || $registration->opportunity?->id !== $fixed->id || !$registration->owner?->user) {
            return true;
        }

        return !$fixedOpportunity->registrationsOf($registration->owner->user);
    }

    // Diz se a tela é do subsite dos Mestres, onde valem as regras do programa.
    static function isTheme(): bool
    {
        return App::i()->view instanceof \MestresDaCultura\Theme;
    }

    // Festejo é o evento do subsite dos Mestres, pelo dado; o novo é do subsite em que nasce.
    // Sem a oportunidade do programa configurada, vale o domínio.
    static function isFestivity(Event $event): bool
    {
        return self::isProgramSubsite($event->id ? $event->subsite?->id : null, !$event->id);
    }

    // O local do festejo: o espaço do subsite dos Mestres (ver Services\FestivityPlace), pelo mesmo critério.
    static function isFestivityPlace(Space $space): bool
    {
        return self::isProgramSubsite($space->id ? $space->subsite?->id : null, !$space->id);
    }

    private static function isProgramSubsite(?int $subsite, bool $isNew): bool
    {
        $app = App::i();
        $subsite = $isNew ? $app->getCurrentSubsiteId() : $subsite;
        $program = Services\FixedOpportunity::configuredSubsiteId();

        return $program === false ? self::isTheme() && $subsite === $app->getCurrentSubsiteId() : $subsite === $program;
    }

    static function appliesToCurrentUser(): bool
    {
        return self::isTheme() && !App::i()->user->is('admin');
    }

    function fixedOpportunity(): Services\FixedOpportunity
    {
        return $this->fixedOpportunity ??= new Services\FixedOpportunity();
    }

    function festivityOpportunity(): Services\FestivityOpportunity
    {
        return $this->festivityOpportunity ??= new Services\FestivityOpportunity();
    }

    // A oportunidade das mestras e a dos festejos, com as fases de cada uma.
    function programOpportunities(): Services\ProgramOpportunities
    {
        return $this->programOpportunities ??= new Services\ProgramOpportunities($this->fixedOpportunity(), $this->festivityOpportunity());
    }

    function programSeal(): Services\ProgramSeal
    {
        return $this->programSeal ??= new Services\ProgramSeal();
    }

    function festivitySeal(): Services\FestivitySeal
    {
        return $this->festivitySeal ??= new Services\FestivitySeal();
    }

}
