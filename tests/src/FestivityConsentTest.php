<?php

namespace Tests\MDC;

use MDC\Services\FestivityFields;
use MDC\Services\FestivityPublication;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O aceite do termo na inscrição de festejo: obrigatório para enviar e guardado no evento com a data do envio.
 */
class FestivityConsentTest extends TestCase
{
    use FestivityRegistration;
    use OpportunityBuilder;
    use RequestFactory;
    use UserDirector;

    private const SENT_AT = '2026-10-27 09:15:00';

    private function addConsent(): string
    {
        return $this->addFestivityField('checkbox', visible: false, config: [FestivityPublication::EVENT_KEY => FestivityFields::CONSENT], required: true);
    }

    // Lê pelo banco o aceite gravado no evento.
    private function consentOfTheEvent(): string
    {
        return (string) $this->meta('event_meta', $this->event()->id, FestivityFields::CONSENT);
    }

    // Fixa a data de envio da inscrição.
    private function sentEarlier(): void
    {
        $this->app->conn->executeStatement('UPDATE registration SET sent_timestamp = ? WHERE id = ?', [self::SENT_AT, $this->registrationId]);
        $this->app->em->clear();
    }

    function testTheEventKeepsTheSendDateAsTheConsentDate()
    {
        $this->createFestivityRegistration();
        $consent = $this->addConsent();
        $this->fill($consent, '1');
        $this->sentEarlier();

        $this->approve();
        $this->assertSame(self::SENT_AT, $this->consentOfTheEvent(), 'A data do envio');

        $this->approveAgain();
        $this->assertSame(self::SENT_AT, $this->consentOfTheEvent(), 'A nova aprovação não troca a data');
    }

    function testWithoutTheConsentTheEventKeepsNoDate()
    {
        $this->createFestivityRegistration();
        $this->addConsent();
        $this->sentEarlier();

        $this->approve();

        $this->assertSame('', $this->consentOfTheEvent());
    }

    function testADateSetOnTheEventBecomesTheServerClockAndTheSendDateStays()
    {
        $this->createFestivityRegistration();
        $this->fill($this->addConsent(), '1');
        $this->sentEarlier();
        $this->approve();
        $save = function (string $consent) {
            $this->app->em->clear();
            $event = $this->event();
            $this->asSystem(function () use ($event, $consent) {
                $event->{FestivityFields::CONSENT} = $consent;
                $event->save(true);
            });
        };

        $before = date('Y-m-d H:i:s');
        $save('2020-01-01 00:00:00');
        $stamped = $this->consentOfTheEvent();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamped);
        $this->assertGreaterThanOrEqual($before, $stamped, 'Vira a hora do servidor');

        $save(self::SENT_AT);
        $this->assertSame(self::SENT_AT, $this->consentOfTheEvent(), 'A data do envio da inscrição ligada fica');
    }

    function testTheConsentIsRequiredToSend()
    {
        $this->createFestivityRegistration();
        $consent = $this->addConsent();

        $this->assertSame(['O campo é obrigatório.'], $this->registration()->getSendValidationErrors()[$consent] ?? null);

        $this->fill($consent, '1');
        $this->assertArrayNotHasKey($consent, $this->registration()->getSendValidationErrors());
    }
}
