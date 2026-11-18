<?php

namespace Tests\MDC;

use MDC\Services\FestivityFields;
use MDC\Services\FestivityProfile;
use MDC\Services\FestivityPublication;
use MDC\Services\FestivitySeal;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * A pessoa responsável pelo festejo na inscrição: os dados do perfil do dono, que valem na hora, e o contato público
 * do festejo, que vai ao evento na aprovação.
 */
class FestivityResponsibleTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const EMAIL = 'samba.santabarbara@example.com';
    private const PHONE = '(71) 99999-1234';

    /** @return array<string, string> as caixas do "aceito que fique público" e o e-mail e o telefone do festejo */
    private function addContact(): array
    {
        $emailConsent = $this->addFestivityField('checkbox', visible: false);
        $email = $this->addFestivityField('email', visible: false, condition: [$emailConsent, '1'], config: [FestivityPublication::EVENT_KEY => FestivityFields::PUBLIC_EMAIL], required: true);
        $phoneConsent = $this->addFestivityField('checkbox', visible: false);
        $phone = $this->addFestivityField('brPhone', visible: false, condition: [$phoneConsent, '1'], config: [FestivityPublication::EVENT_KEY => FestivityFields::PUBLIC_PHONE], required: true);

        return compact('emailConsent', 'email', 'phoneConsent', 'phone');
    }

    private function profileOfTheEvent(): array
    {
        return (new FestivityProfile(new FestivitySeal, new ProgramSeal))->of($this->event());
    }

    function testTheApprovedContactReachesTheEventAndThePageInsteadOfTheProfile()
    {
        $this->createFestivityRegistration();
        $fields = $this->addContact();
        $owner = $this->registration()->owner;
        $owner->emailPublico = 'perfil@example.com';
        $owner->telefonePublico = '(11) 3333-4444';
        $this->asSystem(fn () => $owner->save(true));

        $this->fill($fields['emailConsent'], '1');
        $this->fill($fields['email'], self::EMAIL);
        $this->fill($fields['phoneConsent'], '1');
        $this->fill($fields['phone'], self::PHONE);

        $this->assertNull($this->event(), 'Antes da aprovação, nada vai à página');

        $this->approve();
        $profile = $this->profileOfTheEvent();

        $this->assertSame([self::EMAIL, self::PHONE], [(string) $this->event()->{FestivityFields::PUBLIC_EMAIL}, (string) $this->event()->{FestivityFields::PUBLIC_PHONE}]);
        $this->assertSame([self::EMAIL, self::PHONE], [$profile['email'], $profile['phone']], 'A página lê o contato do festejo');
    }

    function testUncheckingTheConsentClearsTheContactOfTheEvent()
    {
        $this->createFestivityRegistration();
        $fields = $this->addContact();
        $this->fill($fields['emailConsent'], '1');
        $this->fill($fields['email'], self::EMAIL);
        $this->approve();

        $this->fill($fields['emailConsent'], '');
        $this->approveAgain();

        $this->assertSame(['', ''], [(string) $this->event()->{FestivityFields::PUBLIC_EMAIL}, $this->profileOfTheEvent()['email']]);
    }

    function testTheConsentAsksForTheContact()
    {
        $this->createFestivityRegistration();
        $fields = $this->addContact();

        $this->fill($fields['emailConsent'], '1');

        $this->assertSame(['O campo é obrigatório.'], $this->registration()->getSendValidationErrors()[$fields['email']] ?? null);
        $this->assertArrayNotHasKey($fields['phone'], $this->registration()->getSendValidationErrors(), 'Sem a caixa, nada');
        $this->fill($fields['email'], 'não é e-mail');
        $this->assertSame(['O valor não é um endereço de email válido'], $this->registration()->getSendValidationErrors()[$fields['email']] ?? null);
        $this->fill($fields['phoneConsent'], '1');
        $this->fill($fields['phone'], '123');
        $this->assertSame(['O valor não é um telefone válido'], $this->registration()->getSendValidationErrors()[$fields['phone']] ?? null);
    }

    function testTheProfileFieldsGoToTheProfileAtOnceAndStayOutOfTheApprovedVersion()
    {
        $this->createFestivityRegistration();
        $name = $this->addFestivityField('agent-owner-field', visible: false, config: ['entityField' => 'nomeCompleto'], required: true);

        $this->assertSame(['O campo é obrigatório.'], $this->registration()->getSendValidationErrors()[$name] ?? null);

        $this->fill($name, 'Celina Pereira dos Santos');
        $this->app->em->clear();
        $this->assertSame('Celina Pereira dos Santos', $this->registration()->owner->nomeCompleto, 'Vale na hora, no perfil');

        $this->approve();
        $this->assertArrayNotHasKey($name, $this->approvedVersion()['answers'], 'Fora da versão aprovada');
    }

    function testTheContactKeysTakeOnlyTheirFieldTypes()
    {
        $this->assertTrue(FestivityPublication::acceptsEventKey('email', FestivityFields::PUBLIC_EMAIL));
        $this->assertTrue(FestivityPublication::acceptsEventKey('brPhone', FestivityFields::PUBLIC_PHONE));
        $this->assertFalse(FestivityPublication::acceptsEventKey('text', FestivityFields::PUBLIC_EMAIL));
        $this->assertFalse(FestivityPublication::acceptsEventKey('agent-owner-field', FestivityFields::PUBLIC_PHONE));
    }
}
