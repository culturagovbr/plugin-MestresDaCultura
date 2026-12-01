<?php

namespace Tests\MDC;

use Tests\Abstract\TestCase;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * No subsite dos Mestres, o "Editar perfil" recusa nas redes o link de vídeo, publicação, empresa, pin ou link curto,
 * como o formulário do cadastro; fora dele, segue o core.
 */
class AgentSocialLinksTest extends TestCase
{
    use OutsideTheSubsite;
    use RequestFactory;
    use UserDirector;

    /** @return array{0: int, 1: string} o código da resposta e o aviso da rede */
    private function save(int $agent, string $network, string $value): array
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->PATCH('agent', 'single', [$agent], [$network => $value]), false);

        return [$this->app->response->getStatusCode(), (string) (json_decode((string) $this->app->response->getBody(), true)['data'][$network][0] ?? '')];
    }

    function testTheProfileRefusesTheLinksThatWouldBreakInTheSubsite()
    {
        $user = $this->userDirector->createUser();
        $this->login($user);
        $agent = $user->profile->id;

        $this->assertSame(
            [400, 'Informe só o nome do canal, como @seucanal. Para mostrar um vídeo, use a galeria de vídeos do perfil.'],
            $this->save($agent, 'youtube', 'https://www.youtube.com/watch?v=abc123')
        );
        $this->assertSame(400, $this->save($agent, 'instagram', 'https://www.instagram.com/p/Cx123/')[0]);

        $this->assertSame(200, $this->save($agent, 'youtube', '@zedocacuria')[0], 'O canal passa');
        $this->assertSame('@zedocacuria', $this->app->conn->fetchOne("SELECT value FROM agent_meta WHERE object_id = :id AND key = 'youtube'", ['id' => $agent]));

        $this->assertSame(200, $this->outsideTheSubsite(fn () => $this->save($agent, 'youtube', 'https://www.youtube.com/watch?v=abc123'))[0], 'Fora do subsite, como no core');
    }
}
