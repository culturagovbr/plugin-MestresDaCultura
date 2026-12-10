<?php

namespace MDC\Hooks;

use MDC\Plugin;
use MDC\Services\ProgramFields;
use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\i;

/**
 * Formulário das oportunidades do programa: segue o core, menos para as perguntas, anexos e etapas de que o fluxo
 * depende, que ninguém exclui, duplica com a marca nem muda de tipo.
 */
final class ProgramForm
{
    static function register(Plugin $plugin): void
    {
        $fields = new ProgramFields($plugin->programOpportunities());

        self::refuseRemoval($fields);
        self::keepTheMarks($fields);
        self::refuseImportOverTheForm($plugin);
        self::markOnTheEditor($fields);
        self::offerTheProgramTypesOnlyInTheProgram($plugin);
    }

    // O editor do formulário só oferece os tipos de campo do programa (mdc-*) nas oportunidades do programa.
    private static function offerTheProgramTypesOnlyInTheProgram(Plugin $plugin): void
    {
        App::i()->hook('mapas.printJsObject:before', function () use ($plugin) {
            /** @var \MapasCulturais\Theme $this */
            if (!isset($this->jsObject['registrationFieldTypes'])) {
                return;
            }

            $opportunity = $this->controller->requestedEntity ?? null;

            if ($opportunity instanceof Opportunity) {
                $this->jsObject['registrationFieldTypes'] = self::offeredTypes($plugin, $this->jsObject['registrationFieldTypes'], $opportunity);
            }
        });
    }

    // Fora do programa, um tipo mdc-* só aparece quando a oportunidade já tem campo dele.
    static function offeredTypes(Plugin $plugin, array $types, Opportunity $opportunity): array
    {
        if ($plugin->programOpportunities()->matches($opportunity)) {
            return $types;
        }

        $used = array_map(fn ($field) => $field->fieldType, $opportunity->registrationFieldConfigurations);

        return array_values(array_filter(
            $types,
            fn ($type) => !str_starts_with((string) $type->slug, 'mdc-') || in_array($type->slug, $used, true)
        ));
    }

    // Pergunta, anexo e etapa do programa não são excluídos, nem pelo saasSuperAdmin.
    private static function refuseRemoval(ProgramFields $fields): void
    {
        $app = App::i();

        $app->hook('entity(RegistrationFieldConfiguration).canUser(<<remove|destroy>>)', function ($user, &$result) use ($fields) {
            if ($fields->fieldReason($this)) {
                $result = false;
            }
        });

        $app->hook('entity(RegistrationFileConfiguration).canUser(<<remove|destroy>>)', function ($user, &$result) use ($fields) {
            if ($fields->fileReason($this)) {
                $result = false;
            }
        });

        $app->hook('entity(RegistrationStep).canUser(<<remove|destroy>>)', function ($user, &$result) use ($fields) {
            if ($fields->stepHasProgramFields($this)) {
                $result = false;
            }
        });

        // Na exclusão, a etapa é conferida de novo, fora do cache de permissão.
        $app->hook('DELETE(registrationstep.single):before, GET(registrationstep.delete):before', function () use ($app, $fields) {
            $step = $this->requestedEntity;

            if ($step?->id && $fields->stepHasProgramFields($step)) {
                throw new PermissionDenied($app->user, $step, 'remove');
            }
        });
    }

    // Pela tela, a pergunta nova nasce sem as marcas e a edição mantém as gravadas; o tipo do programa não muda.
    private static function keepTheMarks(ProgramFields $fields): void
    {
        $app = App::i();

        $app->hook('POST(registrationfieldconfiguration.index):data, <<PUT|PATCH>>(registrationfieldconfiguration.single):data', function (&$data) {
            $field = $this->requestedEntity;

            if (!array_key_exists('config', $data) || (!$field?->id && !is_array($data['config']))) {
                return;
            }

            $sent = ProgramFields::withoutMarks(is_array($data['config']) ? $data['config'] : []);
            $data['config'] = $field?->id ? array_merge($sent, ProgramFields::marksOf((array) $field->config)) : $sent;
        });

        $app->hook('entity(RegistrationFieldConfiguration).validationErrors', function (array &$errors) use ($app, $fields) {
            $controller = $app->view->controller ?? null;
            $fromScreen = $controller?->id === 'registrationfieldconfiguration' && $controller->action === 'index';

            if ($message = $fields->typeError($this)) {
                $errors['fieldType'][] = $message;
            }

            if (($fromScreen || $this->id) && ($message = $fields->repeatError($this))) {
                $errors['fieldType'][] = $message;
            }
        });
    }

    // Importar por cima de um formulário do programa já montado é recusado; vazio, importa.
    private static function refuseImportOverTheForm(Plugin $plugin): void
    {
        $app = App::i();
        $program = $plugin->programOpportunities();
        $message = i::__('O formulário do programa já existe; importar acrescentaria cópias das perguntas.');

        $hasForm = fn (?Opportunity $opportunity) => $program->registrationPhaseOf($opportunity)
            && (count($opportunity->registrationFieldConfigurations) || count($opportunity->registrationFileConfigurations));

        $app->hook('POST(opportunity.importfields):before', function () use ($app, $hasForm) {
            $opportunity = $app->repo('Opportunity')->find((int) ($this->urlData['id'] ?? 0));

            if ($hasForm($opportunity)) {
                throw new PermissionDenied($app->user, $opportunity, 'importFields');
            }
        });

        $app->hook('entity(Opportunity).importFields:before', function () use ($hasForm, $message) {
            if ($hasForm($this)) {
                throw new \RuntimeException($message);
            }
        });
    }

    // No editor do formulário, as perguntas e os anexos do programa vão com o motivo para o selo.
    private static function markOnTheEditor(ProgramFields $fields): void
    {
        $app = App::i();

        $app->hook('GET(embedtools.formbuilder):before', function () use ($app, $fields) {
            $reasons = $fields->reasons($app->repo('Opportunity')->find((int) ($this->urlData['id'] ?? 0)));

            if ($reasons) {
                $app->view->jsObject['mdcProgramFields'] = $reasons;
                $app->view->enqueueScript('app', 'mdc-form-builder-program', 'js/form-builder-program.js', ['mapasculturais']);
            }
        });
    }
}
