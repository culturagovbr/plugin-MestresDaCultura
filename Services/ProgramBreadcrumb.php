<?php

namespace MDC\Services;

use MapasCulturais\App;
use MapasCulturais\i;

/**
 * O caminho (breadcrumb) das telas do cadastro e da moderação do programa: a mestra passa pelo painel; o moderador,
 * pela lista da moderação dele.
 */
class ProgramBreadcrumb
{
    /**
     * Ficha ou formulário: Início › Painel de controle › Cadastro; no festejo, Início › Painel de controle › Meus
     * festejos › nome do festejo. No formulário, o último leva à ficha.
     */
    static function registration(string $singleUrl, bool $isForm, ?string $festivity = null): array
    {
        $app = App::i();
        $registration = ['label' => $festivity ?? i::__('Cadastro')];

        if ($isForm) {
            $registration['url'] = $singleUrl;
        }

        return [
            ['label' => i::__('Início'), 'url' => $app->createUrl('site', 'index')],
            ['label' => i::__('Painel de controle'), 'url' => $app->createUrl('panel', 'index')],
            ...($festivity === null ? [] : [['label' => i::__('Meus festejos'), 'url' => $app->createUrl('mdc', 'myFestivities')]]),
            $registration,
        ];
    }

    /**
     * Tela de avaliação: Início › Painel de controle › Moderação de Mestras e Mestres, ou de Festejos
     * Populares (a "Lista de Avaliações" do core) › avaliação.
     */
    static function evaluation(array $core, bool $festivity = false): array
    {
        $app = App::i();
        $list = $core[3]['url'] ?? $app->createUrl('panel', 'evaluations');

        return [
            ['label' => i::__('Início'), 'url' => $app->createUrl('site', 'index')],
            ['label' => i::__('Painel de controle'), 'url' => $app->createUrl('panel', 'index')],
            ['label' => $festivity ? i::__('Moderação de Festejos Populares') : i::__('Moderação de Mestras e Mestres'), 'url' => $list],
            end($core) ?: ['label' => i::__('Formulário de avaliação')],
        ];
    }

    /**
     * O próprio perfil da mestra e do moderador: Início › Painel de controle › Meu perfil; na edição, o perfil leva à
     * página dele e vem "Editar perfil".
     */
    static function profile(string $singleUrl, bool $isEdit): array
    {
        $app = App::i();
        $path = [
            ['label' => i::__('Início'), 'url' => $app->createUrl('site', 'index')],
            ['label' => i::__('Painel de controle'), 'url' => $app->createUrl('panel', 'index')],
            ['label' => i::__('Meu perfil')],
        ];

        if ($isEdit) {
            $path[2]['url'] = $singleUrl;
            $path[] = ['label' => i::__('Editar perfil')];
        }

        return $path;
    }

    // Página do festejo e perfil público da mestra: Início › a busca (Festejos Populares ou Mestras e Mestres) › nome.
    static function festivity(string $name): array
    {
        $app = App::i();

        return [
            ['label' => i::__('Início'), 'url' => $app->createUrl('site', 'index')],
            ['label' => i::__('Festejos Populares'), 'url' => $app->createUrl('mdc', 'festivities')],
            ['label' => $name],
        ];
    }

    static function master(string $name): array
    {
        $app = App::i();

        return [
            ['label' => i::__('Início'), 'url' => $app->createUrl('site', 'index')],
            ['label' => i::__('Rede Nacional de Mestras e Mestres'), 'url' => $app->createUrl('mdc', 'masters')],
            ['label' => $name],
        ];
    }
}
