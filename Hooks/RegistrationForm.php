<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services;
use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/**
 * Formulário do programa: campos próprios no entity-field, validações, leitura da ficha (v1, fotos, PDF), seções,
 * idade, caminho de navegação, uma inscrição por pessoa nas mestras e links do agente sem mexer nos vídeos.
 */
final class RegistrationForm
{
    /** Telas do v1 que só exibem a inscrição; as que salvam não entram aqui. */
    private const V1_READING_ACTIONS = ['registrationview', 'registrationevaluationtionformview'];

    static function register(Plugin $plugin): void
    {
        self::renderFieldComponents($plugin);
        self::validateOwnFields($plugin);
        self::validatePrizeIdOnSend($plugin);
        self::validateRegionOnSend($plugin);
        self::validateFestivityFieldsOnSend($plugin);
        self::freezeOwnFieldsOnSend($plugin);
        self::copyTheGenderAnswerOnSend($plugin);
        self::hideTheEmptyOwnerAddress($plugin);
        self::showFieldsOnV1Reading($plugin);
        self::renderPhotoViewer($plugin);
        self::showFieldsAsTextInPdf($plugin);
        self::limitToOneRegistrationPerUser($plugin);
        self::fixTheProgramBreadcrumbs($plugin);
        self::speakOfTheFestivity($plugin);
        self::speakOfTheUpdate($plugin);
        self::markFormSections($plugin);
        self::showAgeInForm($plugin);
        self::prefillThePublicContacts($plugin);
        self::filterStatesByRegion($plugin);
        self::adjustTheProgramAttachments($plugin);
        self::adjustTheProgramSummary($plugin);
        self::saveOnlyTheLinksFromTheLinksField($plugin);
        self::nameTheMasterDataInTheFicha($plugin);
        self::refuseBrokenSocialLinks($plugin);
    }

    // No programa, cada rede do perfil (mestras) e do festejo recusa link de vídeo, publicação, empresa, pin ou link
    // curto, com o aviso do que informar.
    private static function refuseBrokenSocialLinks(Plugin $plugin): void
    {
        $program = $plugin->programOpportunities();

        App::i()->hook('<<PATCH|PUT|POST>>(registration.single):data', function (&$data) use ($program) {
            $registration = $this->requestedEntity;

            if (!$registration instanceof Registration || !$program->includes($registration)) {
                return;
            }

            $where = $program->isFestivityOpportunity($registration->opportunity) ? Services\SocialLink::IN_FESTIVITY_FORM : Services\SocialLink::IN_MASTERS_FORM;
            $errors = [];

            foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
                $network = Services\SocialLink::networkOf($field);
                $message = $network ? Services\SocialLink::refusal($network, $data[$field->fieldName] ?? null, $where) : null;

                if ($message) {
                    $errors[$field->fieldName] = [$message];
                }
            }

            if ($errors) {
                $this->errorJson($errors);
            }
        });
    }

    // Na ficha da mestra, o bloco dos dados do proponente fala de pessoa: CPF, data de nascimento e raça/cor.
    private static function nameTheMasterDataInTheFicha(Plugin $plugin): void
    {
        $program = $plugin->programOpportunities();

        App::i()->hook('view.render(registration/single):before', function () use ($program) {
            $registration = $this->controller->requestedEntity ?? null;

            if (!$registration instanceof Registration || !$program->includes($registration) || $program->isFestivityOpportunity($registration->opportunity)) {
                return;
            }

            Services\ProgramVocabulary::apply([
                'CPF ou CNPJ' => i::__('CPF'),
                'Data de nascimento ou fundação' => i::__('Data de nascimento'),
                'Raça' => i::__('Raça/Cor'),
            ]);
        });
    }

    // No programa, o campo de links do agente grava só os links (Services\AgentLinks); os vídeos do agente ficam.
    private static function saveOnlyTheLinksFromTheLinksField(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('controller(opportunity).registerFieldType(agent-owner-field)', function ($field, &$config) use ($app, $plugin) {
            /** @var Opportunity $this */
            if (($field->config['entityField'] ?? null) !== '@links' || !$plugin->programOpportunities()->matches($this)) {
                return;
            }

            $config['serialize'] = function ($value, ?Registration $registration = null) use ($app) {
                if ($owner = $registration?->owner) {
                    Services\AgentLinks::save($owner, $value);
                    $app->applyHookBoundTo($owner, 'registrationFieldTypes.saveToEntity', ['entity_field' => '@links', 'value' => $value]);
                }

                return is_object($value) || is_array($value) ? json_encode($value) : $value;
            };
        });
    }

    // Os componentes dos campos próprios desenhados dentro do `entity-field`, em toda página, com o valor devolvido
    // como evento de input para o salvamento automático.
    private static function renderFieldComponents(Plugin $plugin): void
    {
        App::i()->hook('template(<<*>>.<<*>>.entity-field-label):after', function () {
            $this->import('mdc-acting-field mdc-festivity-field mdc-festivity-classification mdc-festivity-economy mdc-festivity-checklist mdc-festivity-years mdc-festivity-period mdc-festivity-masters mdc-festivity-agenda mdc-festivity-photos mdc-festivity-video');

            $slug = Services\ActingField::SLUG;
            $festivity = Services\FestivityField::SLUG;
            $classification = Services\FestivityClassificationField::SLUG;
            $economy = Services\FestivityEconomyField::SLUG;
            $accessibility = Services\FestivityAccessibilityField::SLUG;
            $shelter = Services\FestivityShelterField::SLUG;
            $years = Services\FestivityYearsField::SLUG;
            $period = Services\FestivityPeriodField::SLUG;
            $masters = Services\FestivityMastersField::SLUG;
            $agenda = Services\FestivityAgendaField::SLUG;
            $photos = Services\FestivityPhotosField::SLUG;
            $video = Services\FestivityVideoField::SLUG;

            // O festejo do Calendário também: componente próprio dentro do campo do core.
            echo <<<HTML
                <mdc-acting-field v-if="is('{$slug}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-acting-field>
                <mdc-festivity-field v-if="is('{$festivity}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-id="propId" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-field>
                <mdc-festivity-classification v-if="is('{$classification}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-classification>
                <mdc-festivity-economy v-if="is('{$economy}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-economy>
                <mdc-festivity-checklist v-if="is('{$accessibility}')" list="accessibility" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-checklist>
                <mdc-festivity-checklist v-if="is('{$shelter}')" list="shelter" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-checklist>
                <mdc-festivity-years v-if="is('{$years}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-years>
                <mdc-festivity-period v-if="is('{$period}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-period>
                <mdc-festivity-masters v-if="is('{$masters}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-masters>
                <mdc-festivity-agenda v-if="is('{$agenda}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    :field-label="label || description.label" @change="change({ target: { value: \$event } }, true)"></mdc-festivity-agenda>
                <mdc-festivity-photos v-if="is('{$photos}')" :entity="entity" :disabled="readonly || disabled"
                    @change="change({ target: { value: \$event } }, true)"></mdc-festivity-photos>
                <mdc-festivity-video v-if="is('{$video}')" :entity="entity" :prop="prop" :disabled="readonly || disabled"
                    @change="change({ target: { value: \$event } }, true)"></mdc-festivity-video>
            HTML;
        });
    }

    // Valida os campos próprios ao gravar e ao enviar.
    private static function validateOwnFields(Plugin $plugin): void
    {
        App::i()->hook('entity(Registration).sendValidationErrors', function (&$errors) {
            /** @var Registration $this */
            foreach (Services\OwnFields::TYPES as $type) {
                foreach ($type::fieldsOf($this) as $field) {
                    $value = $this->{$field->fieldName};

                    if ($value !== null && $message = $type::error($this, $field->fieldName, $value)) {
                        $errors[$field->fieldName][] = $message;
                    }
                }
            }
        });
    }

    // No envio, a cidade é da região escolhida (Services\AddressRegion).
    private static function validateRegionOnSend(Plugin $plugin): void
    {
        App::i()->hook('entity(Registration).sendValidationErrors', function (&$errors) {
            /** @var Registration $this */
            if ($error = Services\AddressRegion::errorOf($this)) {
                [$field, $message] = $error;
                $errors[$field][] = $message;
            }
        });
    }

    // No envio, o premiado pelo MinC informa o ID do painel ou marca que não o localizou (Services\PrizeId).
    private static function validatePrizeIdOnSend(Plugin $plugin): void
    {
        App::i()->hook('entity(Registration).sendValidationErrors', function (&$errors) {
            /** @var Registration $this */
            $fields = Services\PrizeId::fieldsOf($this);

            if ($fields && Services\PrizeId::isMissing($this->{$fields['id']->fieldName}, $this->{$fields['notFound']->fieldName})) {
                $errors[$fields['id']->fieldName][] = Services\PrizeId::message();
            }
        });
    }

    // No envio, o ano e as edições do festejo ficam nos limites de FestivityFields, e as redes passam pela validação do
    // evento.
    private static function validateFestivityFieldsOnSend(Plugin $plugin): void
    {
        App::i()->hook('entity(Registration).sendValidationErrors', function (&$errors) {
            /** @var Registration $this */
            foreach ($this->opportunity->registrationFieldConfigurations as $field) {
                $key = Services\FestivityPublication::markOf($field);

                if (!is_string($key) || !$this->isFieldVisisble($field)) {
                    continue;
                }

                $value = $this->{$field->fieldName};
                $message = Services\FestivityFields::numberError($key, $value) ?? Services\FestivityFields::networkError($this, $key, $value);

                if ($message) {
                    $errors[$field->fieldName][] = $message;
                }
            }
        });
    }

    // No programa, o gênero da cópia do agente guardada na inscrição é a resposta da pergunta de gênero.
    private static function copyTheGenderAnswerOnSend(Plugin $plugin): void
    {
        $program = $plugin->programOpportunities();

        App::i()->hook('entity(Registration).getAgentsData:after', function (&$data) use ($program) {
            /** @var Registration $this */
            if (!isset($data['owner']) || !$program->includes($this)) {
                return;
            }

            $this->registerFieldsMetadata();

            foreach ($this->opportunity->registrationFieldConfigurations as $field) {
                if ($field->fieldType === 'agent-owner-field' && ($field->config['entityField'] ?? null) === 'genero') {
                    $answer = $this->{$field->fieldName};

                    if (is_string($answer) && $answer !== '') {
                        $data['owner']['genero'] = $answer;
                    }

                    return;
                }
            }
        });
    }

    // No programa, o endereço da cópia do agente feito só de pontuação sai vazio da página: a linha "Endereço" some.
    private static function hideTheEmptyOwnerAddress(Plugin $plugin): void
    {
        $program = $plugin->programOpportunities();

        App::i()->hook('view.requestedEntity(Registration).result', function (&$entity) use ($program) {
            $address = $entity['agentsData']['owner']['endereco'] ?? null;
            $registration = $this->controller->requestedEntity ?? null;

            if (is_string($address) && !preg_match('/[\p{L}\p{N}]/u', $address)
                && $registration instanceof Registration && $program->includes($registration)) {
                $entity['agentsData']['owner']['endereco'] = '';
            }
        });
    }

    // Regrava cada campo próprio no envio: o espelho das árvores fica com os nomes desse momento. No programa, as fotos
    // e os vídeos do perfil ficam também na resposta da inscrição.
    private static function freezeOwnFieldsOnSend(Plugin $plugin): void
    {
        $program = $plugin->programOpportunities();

        App::i()->hook('entity(Registration).send:before', function () use ($program) {
            /** @var Registration $this */
            $this->registerFieldsMetadata();

            $fields = [];

            foreach (Services\OwnFields::TYPES as $type) {
                array_push($fields, ...array_values($type::fieldsOf($this)));
            }

            if ($program->includes($this)) {
                array_push($fields, ...array_values(Services\AgentMediaView::fieldsOf($this)));
            }

            foreach ($fields as $field) {
                $this->{$field->fieldName} = $this->{$field->fieldName};
            }

            // Os demais links ficam só com os endereços preenchidos que não são vídeo.
            if ($program->includes($this)) {
                foreach ($this->opportunity->registrationFieldConfigurations as $field) {
                    if ($field->fieldType === 'agent-owner-field' && ($field->config['entityField'] ?? null) === Services\AgentMediaView::LINKS && $this->isFieldVisisble($field)) {
                        $this->{$field->fieldName} = Services\AgentLinks::answer($this->{$field->fieldName});
                    }
                }
            }
        });
    }

    // Nas telas de leitura do v1, os campos próprios, as fotos e vídeos, as redes sociais e o festejo do Calendário vão
    // em HTML, com o CSS e o JS do plugin.
    private static function showFieldsOnV1Reading(Plugin $plugin): void
    {
        $app = App::i();

        $isV1Reading = function () use ($app): bool {
            $controller = $app->view->controller ?? null;

            return $controller?->id === 'embedtools' && in_array($controller->action, self::V1_READING_ACTIONS, true);
        };

        $app->hook('view.render(<<*>>):before', function () use ($app, $isV1Reading) {
            if ($isV1Reading()) {
                $app->view->enqueueStyle('app', 'mdc-v1-reading', 'css/plugin-MDC.css', ['main']);
                $app->view->enqueueScript('app', 'mdc-v1-reading', 'js/plugin-MDC.js');
            }
        });

        // O campo do vídeo do festejo sai com o tipo próprio, para o v1 mostrar o HTML da miniatura.
        $app->hook('entity(RegistrationFieldConfiguration).jsonSerialize', function (&$result) use ($isV1Reading) {
            if ($isV1Reading() && ($this->config['mdcRole'] ?? null) === Services\FestivityFields::VIDEO_ROLE) {
                $result['fieldType'] = Services\FestivityFields::VIDEO_ROLE;
            }
        });

        $app->hook('entity(Registration).jsonSerialize', function (&$result) use ($isV1Reading, $plugin) {
            /** @var Registration $this */
            if (!$isV1Reading()) {
                return;
            }

            // Cada campo próprio vai em HTML, a partir da resposta gravada.
            foreach (Services\OwnFields::TYPES as $type) {
                foreach ($type::fieldsOf($this) as $field) {
                    if (is_array($result[$field->fieldName] ?? null)) {
                        $result[$field->fieldName] = $type::toHtml($result[$field->fieldName], $this);
                    }
                }
            }

            // O vídeo do festejo vai em miniatura, como os vídeos do agente.
            foreach (Services\FestivityFields::videoFields($this->opportunity) as $field) {
                if (is_string($result[$field->fieldName] ?? null) && trim($result[$field->fieldName]) !== '') {
                    $video = ['value' => trim($result[$field->fieldName]), 'title' => i::__('Vídeo do festejo')];
                    $result[$field->fieldName] = Services\AgentMediaView::videos([$video]);
                }
            }

            // Fotos e vídeos do agente em HTML (AgentMediaView), só nas oportunidades do programa.
            if (!$plugin->programOpportunities()->includes($this)) {
                return;
            }

            foreach (Services\AgentMediaView::fieldsOf($this) as $field) {
                if (is_array($result[$field->fieldName] ?? null)) {
                    $result[$field->fieldName] = Services\AgentMediaView::toHtml($field, $result[$field->fieldName], $this->owner);
                }
            }

            // Cada rede social vira link do perfil (SocialLink).
            foreach ($this->opportunity->registrationFieldConfigurations as $field) {
                $network = Services\SocialLink::networkOf($field);

                if ($network && is_string($result[$field->fieldName] ?? null) && trim($result[$field->fieldName]) !== '') {
                    $result[$field->fieldName] = Services\SocialLink::html($network, $result[$field->fieldName]);
                }
            }

            // O festejo do Calendário pelo nome, como no PDF.
            foreach ($this->opportunity->registrationFieldConfigurations as $field) {
                if ($field->fieldType === Services\FestivityField::SLUG && is_string($result[$field->fieldName] ?? null) && $result[$field->fieldName] !== '') {
                    $result[$field->fieldName] = htmlspecialchars((string) Services\FestivityField::toText($result[$field->fieldName]), ENT_QUOTES);
                }
            }
        });
    }

    // A foto clicada na ficha do v1 abre na página de cima.
    private static function renderPhotoViewer(Plugin $plugin): void
    {
        App::i()->hook('template(<<*>>.<<*>>.main-header):after', function () {
            $this->import('mdc-photo-viewer');

            echo '<mdc-photo-viewer></mdc-photo-viewer>';
        });
    }

    // No PDF da ficha, cada campo próprio sai em texto, e o festejo pelo nome.
    private static function showFieldsAsTextInPdf(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('entity(Opportunity).registrationMetadata', function () use ($app) {
            /** @var Opportunity $this */
            $controller = $app->view->controller ?? null;

            if ($controller?->id !== 'registration' || $controller->action !== 'exportPDF') {
                return;
            }

            $definitions = $app->getRegisteredMetadata(Registration::class);

            $types = array_combine(array_map(fn ($type) => $type::SLUG, Services\OwnFields::TYPES), Services\OwnFields::TYPES);

            foreach ($this->registrationFieldConfigurations as $field) {
                if (isset($types[$field->fieldType], $definitions[$field->fieldName])) {
                    $definitions[$field->fieldName]->unserialize = [$types[$field->fieldType], 'unserializeAsText'];
                }
                // O festejo pelo nome, e não pelo id.
                if ($field->fieldType === Services\FestivityField::SLUG && isset($definitions[$field->fieldName])) {
                    $definitions[$field->fieldName]->unserialize = [Services\FestivityField::class, 'toText'];
                }
            }
        });
    }

    // Uma inscrição por pessoa, e não por agente responsável.
    private static function limitToOneRegistrationPerUser(Plugin $plugin): void
    {
        App::i()->hook('entity(Registration).validations', function (&$validations) {
            $validations['owner']['\MDC\Plugin::isTheOnlyRegistrationOfTheUser($this)'] =
                i::__('Você já tem um cadastro nesta oportunidade.');
        });
    }

    // Nos formulários do programa, a janela de envio dos anexos mostra o arquivo escolhido no lugar do título, os
    // comprovantes das mestras pedem o anexo pelo botão (registration-files.js) e a nota de cada pergunta e anexo abre
    // pelo "?" (registration-help-field.js e registration-help-file.js).
    private static function adjustTheProgramAttachments(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('mapas.printJsObject:before', function () use ($program) {
            $registration = $this->controller->requestedEntity ?? null;

            if (!Plugin::isTheme() || $this->controller->id !== 'registration' || !$registration instanceof Registration
                || !$program->includes($registration)) {
                return;
            }

            $button = i::__('Clique aqui para anexar o seu comprovante');
            $this->jsObject['config']['mdcFieldHelp'] = ['label' => i::__('Ver explicação')];
            $this->jsObject['config']['mdcRegistrationFiles'] = [
                'chosen' => i::__('Arquivo escolhido:'),
                'buttons' => array_fill_keys(Services\RecognitionStep::proofGroups($registration->opportunity), $button),
            ];
        });

        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'entity-file' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-registration-files', 'js/registration-files.js', ['entity-file']);
                $this->enqueueScript('components', 'mdc-registration-help-file', 'js/registration-help-file.js', ['entity-file', 'mdc-registration-files']);
            }

            if ($component === 'entity-field' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-registration-help-field', 'js/registration-help-field.js', ['entity-field']);
            }
        }, 1000);
    }

    // Na avaliação e na impressão de cadastro do programa, o resumo do proponente mostra a localização só com posição
    // no mapa (registration-summary-agent.js) e fica sem o cartão do nome do projeto (registration-summary-project.js).
    private static function adjustTheProgramSummary(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('mapas.printJsObject:before', function () use ($program) {
            $controller = $this->controller;
            $registration = $controller->requestedEntity ?? null;

            if (Plugin::isTheme() && $controller->id === 'registration' && in_array($controller->action, ['evaluation', 'registrationPrint'], true)
                && $registration instanceof Registration && $program->includes($registration)) {
                $this->jsObject['config']['mdcProgramSummary'] = true;
            }
        });

        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            $scripts = ['mc-summary-agent-info' => 'registration-summary-agent', 'mc-summary-project' => 'registration-summary-project'];

            if (isset($scripts[$component]) && Plugin::isTheme()) {
                $this->enqueueScript('components', "mdc-{$scripts[$component]}", "js/{$scripts[$component]}.js", [$component]);
            }
        }, 1000);
    }

    // Caminho de navegação do programa na inscrição e na avaliação, antes de ir para a tela (Services\ProgramBreadcrumb).
    private static function fixTheProgramBreadcrumbs(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('mapas.printJsObject:before', function () use ($app, $program) {
            $controller = $this->controller;
            $registration = $controller->requestedEntity ?? null;
            // Lê como lista a propriedade mágica do tema.
            $current = array_values((array) $this->breadcrumb);

            if (!Plugin::isTheme() || $controller->id !== 'registration' || !$registration instanceof Registration || !$current
                || !$program->includes($registration)) {
                return;
            }

            $festivity = $program->isFestivityOpportunity($registration->opportunity);

            if ($controller->action === 'evaluation') {
                $breadcrumb = Services\ProgramBreadcrumb::evaluation($current, $festivity);
            } else {
                $isForm = $controller->action === 'registrationEdit' || (end($current)['label'] ?? null) === i::__('Formulário');
                $own = $registration->owner?->user?->id === App::i()->user->id;
                $name = $festivity && $own ? Services\FestivityList::titleOf($registration) : null;
                $breadcrumb = Services\ProgramBreadcrumb::registration($registration->singleUrl, $isForm, $name);
            }

            $this->breadcrumb = $breadcrumb;
            $this->jsObject['config']['mdcRegistrationExit'] = $festivity ? $app->createUrl('mdc', 'myFestivities') : $app->createUrl('panel', 'index');

            if (isset($this->jsObject['breadcrumb'])) {
                $this->jsObject['breadcrumb'] = $breadcrumb;
            }
        });

        // O "Sair" do formulário (registration-exit.js) e a etapa e o campo nos erros de salvamento (registration-save-errors.js).
        $app->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'registration-actions' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-registration-exit', 'js/registration-exit.js', ['registration-actions']);
                $this->enqueueScript('components', 'mdc-registration-save-errors', 'js/registration-save-errors.js', ['registration-actions']);
            }
        }, 1000);
    }

    // Os estados filtrados pela região escolhida (select-municipio-region.js).
    private static function filterStatesByRegion(Plugin $plugin): void
    {
        App::i()->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'select-municipio' && Plugin::isTheme()) {
                $this->jsObject['config']['mdcAddressRegions'] = Services\AddressRegion::STATES;
                $this->enqueueScript('components', 'mdc-select-municipio-region', 'js/select-municipio-region.js', ['select-municipio']);
            }
        }, 1000);
    }

    // O contato público aceito vem preenchido com o privado (registration-contacts.js).
    private static function prefillThePublicContacts(Plugin $plugin): void
    {
        App::i()->hook('Theme::enqueueComponentScript', function ($result, string $component) {
            if ($component === 'registration-form' && Plugin::isTheme()) {
                $this->enqueueScript('components', 'mdc-registration-contacts', 'js/registration-contacts.js', ['registration-form']);
            }
        }, 1000);
    }

    // As telas da inscrição de festejo dizem "festejo".
    private static function speakOfTheFestivity(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('GET(registration.<<*>>):before', function () use ($app, $program) {
            if (!Plugin::isTheme() || !Services\ProgramVocabulary::appliesTo($app->user)) {
                return;
            }

            $registration = $this->requestedEntity;

            if ($registration instanceof Registration && $program->isFestivityOpportunity($registration->opportunity)) {
                Services\ProgramVocabulary::apply(Services\ProgramVocabulary::FESTIVITY_REGISTRATION_PHRASES);
            }
        });
    }

    // Com a alteração do cadastro aprovado aberta, o envio diz que é uma alteração.
    private static function speakOfTheUpdate(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();

        $app->hook('GET(registration.<<*>>):before', function () use ($app, $program) {
            if (!Plugin::isTheme() || !Services\ProgramVocabulary::appliesTo($app->user)) {
                return;
            }

            $registration = $this->requestedEntity;

            if (!$registration instanceof Registration || !$program->includes($registration)
                || Services\ApprovedUpdate::situationOf($registration) !== Services\ApprovedUpdate::OPEN) {
                return;
            }

            Services\ProgramVocabulary::apply($program->isFestivityOpportunity($registration->opportunity)
                ? Services\ProgramVocabulary::FESTIVITY_UPDATE_PHRASES
                : Services\ProgramVocabulary::UPDATE_PHRASES);
        }, 11);
    }

    // No subsite, as seções do formulário ganham o nome como marca, para o ícone de cada uma (mdc-section-marks).
    private static function markFormSections(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('component(registration-form):end', function () use ($app) {
            if (Plugin::isTheme()) {
                $this->import('mdc-section-marks');
                echo '<mdc-section-marks></mdc-section-marks>';
            }
        });
    }

    // A idade calculada da data de nascimento, abaixo do campo do formulário que grava nela (ver o componente mdc-age).
    private static function showAgeInForm(Plugin $plugin): void
    {
        $app = App::i();

        $app->hook('template(<<*>>.<<*>>.entity-field):end', function () use ($app) {
            if (Plugin::isTheme()) {
                $this->import('mdc-age');
                echo '<mdc-age v-if="description?.registrationFieldConfiguration?.config?.entityField === \'dataDeNascimento\'" :value="entity[prop]"></mdc-age>';
            }
        });
    }
}
