<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Agent;
use MapasCulturais\Entities\MetaList;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

// Os vídeos do perfil ficam na resposta da inscrição do programa: no envio e, nas já enviadas, pela atualização.
class AgentMediaFreezeTest extends TestCase
{
    use CapturesLog;
    use MastersAsProgram;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RunsDbUpdate;
    use UserDirector;

    private Opportunity $opportunity;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('portfolio')
                ->createField('videos', 'agent-owner-field', title: 'Vídeo', config: ['entityField' => '@videos'])
                ->createField('links', 'agent-owner-field', title: 'Demais links', config: ['entityField' => '@links'])
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        $this->useAsProgram($this->opportunity->id);
    }

    private function registration(): Registration
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();

        return $registration;
    }

    private function video(Agent $agent, string $url): MetaList
    {
        $item = new MetaList;
        $item->owner = $agent;
        $item->group = 'videos';
        $item->title = 'Minha história';
        $item->value = $url;
        $item->save(true);

        return $item;
    }

    private function answer(Registration $registration): ?string
    {
        return $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', [
            'id' => $registration->id,
            'key' => $this->opportunityBuilder->getFieldName('videos', $this->opportunity),
        ]) ?: null;
    }

    function testTheSendingKeepsTheVideoOfTheProfileInTheAnswer()
    {
        $registration = $this->registration();
        $video = $this->video($registration->owner, 'https://www.youtube.com/watch?v=historia');

        $registration->send();

        $this->assertStringContainsString('watch?v=historia', (string) $this->answer($registration));
        $this->assertSame([$video->id], array_column($this->app->conn->fetchAllAssociative(
            "SELECT id FROM metalist WHERE object_id = :agent AND grp = 'videos'", ['agent' => $registration->owner->id]
        ), 'id'), 'O vídeo do perfil fica o mesmo, sem cópia');
    }

    function testTheSendingLeavesInTheLinksOnlyFilledAddressesThatAreNotVideos()
    {
        $registration = $this->registration();
        $name = $this->opportunityBuilder->getFieldName('links', $this->opportunity);
        $registration->{$name} = [
            ['title' => 'Matéria', 'value' => 'https://www.gov.br/cultura'],
            ['title' => '', 'value' => ''],
            ['title' => 'Outro vídeo', 'value' => 'https://vimeo.com/76979871'],
            ['title' => 'Mais um', 'value' => 'https://youtu.be/abc'],
        ];
        $registration->save(true);
        $this->assertCount(4, json_decode((string) $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration->id, 'key' => $name]), true), 'Antes do envio, a resposta como veio da tela');

        $registration->send();

        $saved = json_decode((string) $this->app->conn->fetchOne('SELECT value FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration->id, 'key' => $name]), true);
        $this->assertSame(['https://www.gov.br/cultura'], array_column((array) $saved, 'value'));
    }

    function testTheUpdateFillsTheEmptyAnswersOfSentRegistrations()
    {
        $empty = $this->registration();
        $own = $this->registration();
        $field = $this->opportunityBuilder->getFieldName('videos', $this->opportunity);

        foreach ([$empty, $own] as $registration) {
            $this->app->conn->executeStatement('UPDATE registration SET status = 1 WHERE id = :id', ['id' => $registration->id]);
            $this->app->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $registration->id, 'key' => $field]);
            $this->app->conn->insert('registration_meta', [
                'id' => $this->app->conn->fetchOne("SELECT nextval('registration_meta_id_seq')"),
                'object_id' => $registration->id,
                'key' => $field,
                'value' => $registration === $own ? '[{"title":"Gravado","value":"https://vimeo.com/1"}]' : '[]',
            ]);
            $this->video($registration->owner, 'https://www.youtube.com/watch?v=perfil');
        }

        $this->assertSame([], $this->runUpdate('mdc: guarda nas inscrições enviadas os vídeos e as fotos do perfil', $this->opportunity));
        $this->assertStringContainsString('watch?v=perfil', (string) $this->answer($empty));
        $this->assertStringContainsString('vimeo.com/1', (string) $this->answer($own), 'A resposta já gravada fica como está');
    }
}
