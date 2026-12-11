<?php

namespace Tests\MDC;

use MailNotification\JobTypes\SendMailNotification;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\User;
use MDC\Services\Moderation;
use MDC\Services\ProgramMails;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * A inscrição de festejo recebe os e-mails e os avisos do sino com texto de festejo; a das mestras, os da Rede.
 */
class FestivityMailsTest extends TestCase
{
    use OpportunityBuilder;
    use ProgramOpportunity;
    use RegistrationDirector;
    use UserDirector;

    private Registration $masters;

    private Registration $festivity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->masters = $this->registrationDirector->createDraftRegistrations($this->createProgramOpportunity(), 1)[0];
        $this->festivity = $this->registrationDirector->createDraftRegistrations($this->createFestivityOpportunity(), 1)[0];
    }

    // O modelo que o módulo do core agendaria, depois dos ganchos.
    private function coreTemplateFor(Registration $registration, string $hook, string $template): string
    {
        $enable = true;
        $params = [];
        $this->app->applyHook($hook, [&$registration, &$template, &$enable, &$params]);

        return $template;
    }

    /** @return string[] os modelos dos e-mails agendados para a inscrição */
    private function queuedTemplatesOf(Registration $registration): array
    {
        $metadata = $this->app->conn->fetchFirstColumn('SELECT metadata::text FROM job WHERE name = :name AND metadata::text LIKE :id', [
            'name' => SendMailNotification::SLUG,
            'id' => '%"registrationId":' . $registration->id . '%',
        ]);

        return array_map(fn ($row) => json_decode($row, true)['template'] ?? '', $metadata);
    }

    /** @return string[] */
    private function noticesOf(User $user): array
    {
        return $this->app->conn->fetchFirstColumn('SELECT message FROM notification WHERE user_id = :user ORDER BY id', ['user' => $user->id]);
    }

    private function callPrivate(string $method, ...$args): void
    {
        (new \ReflectionMethod(Moderation::class, $method))->invoke(new Moderation, ...$args);
    }

    /** @return string[] os modelos agendados pelas chamadas da moderação */
    private function sendAllModerationMails(Registration $registration, User $valuer): array
    {
        $before = $this->queuedTemplatesOf($registration);
        $this->callPrivate('notifyOwner', $registration, [['name' => 'field_1', 'label' => 'Nome', 'obs' => 'Sem comprovação']]);
        (new Moderation)->confirmResend($registration);
        (new Moderation)->notifyApproved($registration, 'https://certificado.test/1');
        $this->callPrivate('notifyValuer', $registration, $valuer);

        return array_values(array_diff($this->queuedTemplatesOf($registration), $before));
    }

    private function assertFestivityText(string $text, string $where): void
    {
        $this->assertStringContainsStringIgnoringCase('festejo', $text, "{$where}: fala do festejo");
        $this->assertDoesNotMatchRegularExpression('/mestr|Rede/iu', $text, "{$where}: sem texto de mestra");
    }

    function testTheCoreMailsOfAFestivityAreTheFestivityOnes()
    {
        $this->assertSame(ProgramMails::FESTIVITY_TEMPLATES[ProgramMails::STARTED], $this->coreTemplateFor($this->festivity, 'sendMailNotification.registrationStart:beforeEnqueue', 'start_registration'));
        $this->assertSame(ProgramMails::FESTIVITY_TEMPLATES[ProgramMails::SENT], $this->coreTemplateFor($this->festivity, 'sendMailNotification.registrationSend', 'send_registration'));
        $this->assertSame(ProgramMails::STARTED, $this->coreTemplateFor($this->masters, 'sendMailNotification.registrationStart:beforeEnqueue', 'start_registration'), 'A das mestras segue com o da Rede');
    }

    function testEveryFestivityTemplateHasFestivityTextAndNoMastersText()
    {
        $params = ['userName' => 'Ana', 'valuerName' => 'Bia', 'registrationNumber' => 'on-1', 'registrationLink' => 'https://x.test', 'evaluationLink' => 'https://x.test', 'certificateLink' => 'https://x.test', 'campos' => [['label' => 'Nome', 'obs' => 'x']]];

        foreach (ProgramMails::FESTIVITY_TEMPLATES as $masters => $festivity) {
            $this->assertNotSame($masters, $festivity);
            $message = $this->app->renderMailerTemplate($festivity, $params);
            $this->assertFestivityText($message['title'], "título de {$festivity}");
            $this->assertStringContainsString('Olá', $message['body'], "{$festivity} é encontrado e renderizado");

            $file = dirname((new \ReflectionClass(ProgramMails::class))->getFileName(), 2) . "/templates/pt_BR/{$festivity}.html";
            $this->assertFestivityText(strip_tags(file_get_contents($file)), "texto de {$festivity}");
        }
    }

    // Os e-mails de aprovação chamam de declaração o documento do selo, com o link para ele.
    function testTheApprovalMailsCallTheDocumentADeclaration()
    {
        $params = ['userName' => 'Ana', 'registrationNumber' => 'on-1', 'registrationLink' => 'https://x.test', 'certificateLink' => 'https://declaracao.test/1'];
        $texts = [
            Moderation::MAIL_APPROVED => 'A sua declaração de Mestra e Mestre das Culturas Tradicionais e Populares já está disponível: <a href="https://declaracao.test/1">veja e imprima a declaração</a>.',
            ProgramMails::FESTIVITY_TEMPLATES[Moderation::MAIL_APPROVED] => 'A declaração do festejo já está disponível: <a href="https://declaracao.test/1">veja e imprima a declaração</a>.',
        ];

        foreach ($texts as $template => $text) {
            $body = $this->app->renderMailerTemplate($template, $params)['body'];

            $this->assertStringContainsString($text, $body, $template);
            $this->assertDoesNotMatchRegularExpression('/certificad/iu', strip_tags($body), "{$template} não fala em certificado");
        }
    }

    function testTheModerationMailsAndNoticesOfAFestivityAreTheFestivityOnes()
    {
        $valuer = $this->userDirector->createUser();
        $queued = $this->sendAllModerationMails($this->festivity, $valuer);

        $this->assertEqualsCanonicalizing(
            array_map(fn ($template) => ProgramMails::FESTIVITY_TEMPLATES[$template], [Moderation::MAIL_RETURNED, Moderation::MAIL_CORRECTION_RECEIVED, Moderation::MAIL_APPROVED]),
            $queued,
            'Os e-mails agendados da inscrição de festejo são os do festejo'
        );

        $notices = [...$this->noticesOf($this->festivity->owner->user), ...$this->noticesOf($valuer)];
        $this->assertCount(4, $notices);

        foreach ($notices as $notice) {
            $this->assertFestivityText(strip_tags($notice), 'aviso do sino');
        }
    }

    function testTheMastersMailsAndNoticesStayTheSame()
    {
        $valuer = $this->userDirector->createUser();
        $this->assertEqualsCanonicalizing(
            [Moderation::MAIL_RETURNED, Moderation::MAIL_CORRECTION_RECEIVED, Moderation::MAIL_APPROVED],
            $this->sendAllModerationMails($this->masters, $valuer)
        );

        $notices = implode(' ', [...$this->noticesOf($this->masters->owner->user), ...$this->noticesOf($valuer)]);
        $this->assertStringContainsString('Seu cadastro na Rede Nacional de Mestras e Mestres foi aprovado.', $notices);
        $this->assertStringContainsString('foi corrigido e reenviado pela Mestra ou pelo Mestre.', $notices);
    }
}
