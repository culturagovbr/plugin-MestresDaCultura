<?php

namespace Tests\MDC;

use MDC\Services\ProgramBreadcrumb;
use Tests\Abstract\TestCase;

// A trilha das telas do cadastro e da moderação do programa só leva a páginas que abrem.
class ProgramBreadcrumbTest extends TestCase
{
    function testTheRegistrationPathGoesThroughThePanel()
    {
        $single = ProgramBreadcrumb::registration('http://x/inscricao/7/', false);
        $this->assertSame(['Início', 'Painel de controle', 'Cadastro'], array_column($single, 'label'));
        $this->assertSame([$this->app->createUrl('site', 'index'), $this->app->createUrl('panel', 'index')], array_column(array_slice($single, 0, 2), 'url'));
        $this->assertArrayNotHasKey('url', $single[2], 'Na ficha, o cadastro é a página atual');

        $form = ProgramBreadcrumb::registration('http://x/inscricao/7/', true);
        $this->assertSame('http://x/inscricao/7/', $form[2]['url'] ?? null, 'No formulário, o cadastro leva à ficha');
    }

    function testTheEvaluationPathOpensForTheModerator()
    {
        $core = [
            ['label' => 'Início', 'url' => $this->app->createUrl('panel', 'opportunities')],
            ['label' => 'Painel de controle', 'url' => $this->app->createUrl('panel', 'opportunities')],
            ['label' => 'Minhas Avaliações', 'url' => $this->app->createUrl('panel', 'evaluations')],
            ['label' => 'Lista de Avaliações', 'url' => 'http://x/avaliacoes/9/'],
            ['label' => 'Formulário de avaliação'],
        ];

        $path = ProgramBreadcrumb::evaluation($core);

        $this->assertSame(['Início', 'Painel de controle', 'Moderação de Mestras e Mestres', 'Formulário de avaliação'], array_column($path, 'label'));
        $this->assertSame([$this->app->createUrl('site', 'index'), $this->app->createUrl('panel', 'index'), 'http://x/avaliacoes/9/'], array_column(array_slice($path, 0, 3), 'url'));
        $this->assertNotContains($this->app->createUrl('panel', 'opportunities'), array_column($path, 'url'), 'Nada leva a "Minhas oportunidades"');
    }

    // A trilha do próprio perfil passa pelo painel, e não por "Meus agentes".
    function testTheProfilePathGoesThroughThePanel()
    {
        $single = ProgramBreadcrumb::profile('http://x/agente/5/', false);
        $this->assertSame(['Início', 'Painel de controle', 'Meu perfil'], array_column($single, 'label'));
        $this->assertSame([$this->app->createUrl('site', 'index'), $this->app->createUrl('panel', 'index')], array_column(array_slice($single, 0, 2), 'url'));
        $this->assertArrayNotHasKey('url', $single[2], 'Na página do perfil, ele é a página atual');

        $edit = ProgramBreadcrumb::profile('http://x/agente/5/', true);
        $this->assertSame(['Início', 'Painel de controle', 'Meu perfil', 'Editar perfil'], array_column($edit, 'label'));
        $this->assertSame('http://x/agente/5/', $edit[2]['url'] ?? null, 'Na edição, o perfil leva à página dele');
        $this->assertNotContains($this->app->createUrl('panel', 'agents'), array_column($edit, 'url'), 'Nada leva a "Meus agentes"');
    }

    // A trilha do perfil público da mestra com o selo passa pela busca de Mestras e Mestres.
    function testTheMasterPathGoesThroughTheSearch()
    {
        $path = ProgramBreadcrumb::master('Mestra Maria do Maracatu');

        $this->assertSame(['Início', 'Rede Nacional de Mestras e Mestres', 'Mestra Maria do Maracatu'], array_column($path, 'label'));
        $this->assertSame([$this->app->createUrl('site', 'index'), $this->app->createUrl('mdc', 'masters')], array_column(array_slice($path, 0, 2), 'url'));
        $this->assertArrayNotHasKey('url', $path[2], 'O perfil é a página atual');
    }

    // A trilha da página do festejo passa pela busca de festejos.
    function testTheFestivityPathGoesThroughTheSearch()
    {
        $path = ProgramBreadcrumb::festivity('Samba de Roda de Santa Bárbara');

        $this->assertSame(['Início', 'Festejos Populares', 'Samba de Roda de Santa Bárbara'], array_column($path, 'label'));
        $this->assertSame([$this->app->createUrl('site', 'index'), $this->app->createUrl('mdc', 'festivities')], array_column(array_slice($path, 0, 2), 'url'));
    }
}
