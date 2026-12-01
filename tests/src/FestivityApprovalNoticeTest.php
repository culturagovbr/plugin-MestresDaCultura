<?php

namespace Tests\MDC;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\Entities\Registration;
use MDC\Services\FestivityPublication;
use MDC\Services\ProgramMails;
use MDC\Services\Moderation;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A primeira aprovação do festejo avisa quem cadastrou, por e-mail com o certificado do festejo e no sino; a ficha da
 * inscrição mostra o festejo aprovado com o mesmo certificado.
 */
class FestivityApprovalNoticeTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createFestivityRegistration();
    }

    /** @return array<array{template: string, params: array}> os e-mails de aprovado agendados */
    private function approvalMails(): array
    {
        $template = ProgramMails::FESTIVITY_TEMPLATES[Moderation::MAIL_APPROVED];

        return array_map(fn ($row) => json_decode($row, true), $this->jobs(SendMailNotification::SLUG, "%{$template}%"));
    }

    private function certificateUrl(): string
    {
        return $this->sealRelationOf($this->event())->singleUrl;
    }

    function testTheFirstApprovalSendsTheFestivityMailWithItsCertificate()
    {
        $this->approve();

        $mails = $this->approvalMails();
        $this->assertCount(1, $mails, 'Um e-mail de festejo aprovado');
        $this->assertSame($this->certificateUrl(), $mails[0]['params']['certificateLink'] ?? null, 'Com o certificado do festejo');

        $notices = $this->app->conn->fetchFirstColumn('SELECT message FROM notification WHERE user_id = ?', [$this->registration()->owner->user->id]);
        $this->assertStringContainsString('O cadastro do seu festejo no Calendário de Festejos Populares foi aprovado.', implode(' ', $notices), 'E o aviso no sino');
    }

    function testEachApprovalSendsTheMailLikeTheMasters()
    {
        $this->approve();
        $this->app->conn->executeStatement("UPDATE registration_meta SET value = jsonb_set(value::jsonb, '{evaluatedAt}', '\"2025-12-01 10:00:00\"')::text WHERE object_id = ? AND key = ?", [$this->registrationId, FestivityPublication::APPROVED]);

        $this->approve();

        $this->assertNotSame('2025-12-01 10:00:00', $this->approvedVersion()['evaluatedAt'], 'A segunda aprovação trocou a versão');
        $this->assertCount(2, $this->approvalMails(), 'Cada aprovação avisa, como nas mestras');
    }

    function testOffTheAirAndBackSendsTheMailAgain()
    {
        $this->approve();
        $registration = $this->registration();
        $this->app->disableAccessControl();
        $registration->setStatusToSent();
        $this->registration()->setStatusToApproved();
        $this->app->enableAccessControl();

        $this->assertSame(\MapasCulturais\Entities\Event::STATUS_ENABLED, $this->event()->status, 'De volta ao ar');
        $this->assertCount(2, $this->approvalMails(), 'A nova aprovação avisa');
    }

    function testAFailureOfTheNoticeKeepsTheFestivityPublished()
    {
        $armed = true;
        $this->app->hook('entity(Notification).save:before', function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('falha simulada');
            }
        });

        try {
            $this->approve();
        } finally {
            $armed = false;
        }

        $this->assertSame(\MapasCulturais\Entities\Event::STATUS_ENABLED, $this->event()?->status, 'O festejo fica publicado');
        $this->assertTrue($this->log->hasErrorThatContains("aviso de aprovação do festejo da inscrição {$this->registrationId}"), 'A falha vai ao log');
    }

    function testTheFichaShowsTheApprovedFestivityWithItsCertificate()
    {
        $this->approve();
        $owner = $this->registration()->owner->user;

        $notice = $this->noticeFor($owner);

        $this->assertSame('approved', $notice['status'] ?? null);
        $this->assertTrue($notice['festivity'] ?? null, 'Com o texto do festejo');
        $this->assertSame($this->certificateUrl(), $notice['certificateUrl'] ?? null, 'E o certificado do festejo');

        $manager = $this->noticeFor($this->userDirector->createUser('saasSuperAdmin'));
        $this->assertSame(['approved', true, $this->certificateUrl()], [$manager['status'] ?? null, $manager['manager'] ?? null, $manager['certificateUrl'] ?? null], 'A gestão vê o certificado do festejo');
        $this->assertArrayNotHasKey('update', $manager, 'Sem o atualizar, que é do dono');

        // Fora do ar, sem o aviso de aprovado.
        $registration = $this->registration();
        $this->app->disableAccessControl();
        $registration->setStatusToSent();
        $this->app->enableAccessControl();
        $this->assertNotSame('approved', $this->noticeFor($owner)['status'] ?? null);
    }

    function testTheApprovedTextsOfTheFestivityHaveNoMastersText()
    {
        $texts = require dirname((new \ReflectionClass(Moderation::class))->getFileName(), 2) . '/components/mdc-moderation-notice/texts.php';

        foreach (['festejo aprovado texto', 'festejo certificado nota'] as $key) {
            $this->assertArrayHasKey($key, $texts);
            $this->assertDoesNotMatchRegularExpression('/mestr|Rede|perfil/iu', $texts[$key], $key);
        }
    }
}
