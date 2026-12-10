<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\RegistrationFileConfiguration;
use MDC\Services\FestivityFields;
use MDC\Services\FestivityFiles;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FestivityPhotosField;
use MDC\Services\FixedOpportunity;
use MDC\Services\Moderation;
use OpportunityExporter\Importer;
use Tests\Abstract\TestCase;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\UserDirector;

/**
 * A atualização põe no formulário dos festejos já criado as fotos, o vídeo e os links depois da foto principal, abertos
 * à comissão, e deixa um portfólio só, sem os outros anexos.
 */
class FestivityGalleryFormTest extends TestCase
{
    use CapturesLog;
    use FestivityAsProgram;
    use OpportunityBuilder;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: põe no festejo as fotos, o vídeo e os links e deixa um portfólio só';

    private const VIDEO_UPDATE = 'mdc: põe o vídeo do festejo na galeria de vídeo, com título';

    private const OLD_PORTFOLIO = 'Portfólio do festejo (arquivo 1)';

    private bool $hasProgram = false;

    private function formFile(): array
    {
        $path = dirname((new \ReflectionClass(FestivityOpportunity::class))->getFileName(), 2) . '/data/festejos-oportunidade.json';

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    // O arquivo sem as fotos, o vídeo e os links, com os três anexos do portfólio.
    private function oldFormFile(): array
    {
        $data = $this->formFile();
        $form = &$data['phases'][0]['form'];
        $evaluation = &$data['phases'][0]['evaluationPhase'];
        $new = array_keys(array_filter(
            $form['fields'],
            fn ($field) => in_array($field['fieldType'], [FestivityPhotosField::SLUG, 'links'], true) || ($field['config']['mdcRole'] ?? null) === FestivityFields::VIDEO_ROLE
        ));

        foreach ($new as $reference) {
            unset($form['fields'][$reference], $evaluation['avaliableEvaluationFields'][":{$reference}"]);
        }

        $portfolio = array_search('downloads', $evaluation['mdcOpportunity']['eventFiles'], true);
        $file = &$form['attachments'][ltrim($portfolio, '%')];
        $file['title'] = self::OLD_PORTFOLIO;

        foreach ([2, 3] as $number) {
            $form['attachments']["FILE(zz{$number})"] = ['title' => "Portfólio do festejo (arquivo {$number})", 'displayOrder' => $file['displayOrder'] + $number] + $file;
            $evaluation['mdcOpportunity']['eventFiles']["%FILE(zz{$number})"] = 'downloads';
            $evaluation['avaliableEvaluationFields']["%FILE(zz{$number})"] = 'true';
        }

        return $data;
    }

    private function import(array $data): Opportunity
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = null;
        $opportunity = (new Importer(onwerEntity: $admin->profile, data: $data, dates: true, statusLabels: true, status: Opportunity::STATUS_DRAFT))->import();
        $this->app->em->clear();

        return $this->app->repo('Opportunity')->find($opportunity->id);
    }

    private function update(Opportunity $opportunity): Opportunity
    {
        if (!$this->hasProgram) {
            $this->useAsProgram($opportunity->id);
            $this->hasProgram = true;
        }
        $warnings = $this->runUpdate(self::UPDATE, $opportunity, FestivityOpportunity::CONFIG_KEY);
        $this->assertSame([], preg_grep('/^mdc: /', $warnings), 'Achou a foto principal e o portfólio');
        $this->runUpdate(self::VIDEO_UPDATE, $opportunity, FestivityOpportunity::CONFIG_KEY);
        $this->app->em->clear();

        return $this->app->repo('Opportunity')->find($opportunity->id);
    }

    /** @return list<string> a etapa da apresentação como o dono a vê: tipo e título de cada item, em ordem */
    private function presentation(Opportunity $opportunity): array
    {
        $step = array_values(array_filter($opportunity->registrationSteps->toArray(), fn ($step) => $step->name === 'Apresentação e LGPD'))[0];
        $items = array_filter(
            [...$opportunity->registrationFieldConfigurations, ...$opportunity->registrationFileConfigurations],
            fn ($item) => $item->step->id === $step->id && !$item->conditional
        );
        usort($items, fn ($a, $b) => $a->displayOrder <=> $b->displayOrder);

        return array_map(fn ($item) => ($item instanceof RegistrationFileConfiguration ? 'anexo' : $item->fieldType) . ": {$item->title}", $items);
    }

    /** @return list<string> os itens da apresentação que a comissão vê, por tipo e título */
    private function seenByTheCommission(Opportunity $opportunity): array
    {
        $visible = array_keys(array_filter((array) $opportunity->avaliableEvaluationFields, fn ($value) => $value === 'true'));
        $items = array_filter(
            [...$opportunity->registrationFieldConfigurations, ...$opportunity->registrationFileConfigurations],
            fn ($item) => in_array($item instanceof RegistrationFileConfiguration ? $item->fileGroupName : $item->fieldName, $visible, true)
                && $item->step->name === 'Apresentação e LGPD'
        );
        $titles = array_values(array_map(fn ($item) => $item->title, $items));
        sort($titles);

        return $titles;
    }

    function testTheOldFormEndsLikeTheFile()
    {
        $expected = $this->import($this->formFile());
        $updated = $this->update($this->import($this->oldFormFile()));

        $this->assertSame($this->presentation($expected), $this->presentation($updated));
        $this->assertSame($this->seenByTheCommission($expected), $this->seenByTheCommission($updated), 'A comissão vê as fotos, o vídeo e os links');
        $this->assertSame(array_values(FestivityFiles::marked($expected)), array_values(FestivityFiles::marked($updated)), 'Só um anexo vai ao portfólio');

        $photos = array_values(array_filter($updated->registrationFieldConfigurations, fn ($field) => $field->fieldType === FestivityPhotosField::SLUG))[0];
        $this->assertSame([$photos->fieldName], Moderation::fieldsToReopen($updated, [$photos->fieldName]), 'Reabrir as fotos reabre só as fotos');

        $again = $this->update($updated);
        $this->assertSame($this->presentation($expected), $this->presentation($again), 'Rodar de novo não muda nada');
    }

    function testWithoutTheMainPhotoTheUpdateStaysPending()
    {
        $data = $this->oldFormFile();
        $mark = &$data['phases'][0]['evaluationPhase']['mdcOpportunity']['eventFiles'];
        $mark = array_filter($mark, fn ($group) => $group !== FestivityFiles::PHOTO_GROUP);
        unset($mark);
        $opportunity = $this->import($data);
        $this->useAsProgram($opportunity->id);
        $this->hasProgram = true;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $opportunity->id;
        $log = $this->captureLog();
        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';

        $this->assertFalse($updates[self::UPDATE](), 'Fica pendente');
        $this->assertCount(1, array_filter($log->getRecords(), fn ($record) => $record['level_name'] === 'WARNING'));
        $this->assertNotContains(FestivityPhotosField::SLUG, array_map(fn ($field) => $field->fieldType, $this->app->repo('Opportunity')->find($opportunity->id)->registrationFieldConfigurations));
    }

    function testAPortfolioTitleChangedByHandStays()
    {
        $data = $this->oldFormFile();
        $portfolio = ltrim(array_search('downloads', $data['phases'][0]['evaluationPhase']['mdcOpportunity']['eventFiles'], true), '%');
        $data['phases'][0]['form']['attachments'][$portfolio]['title'] = 'Portfólio da festa';

        $updated = $this->update($this->import($data));

        $this->assertContains('anexo: Portfólio da festa', $this->presentation($updated));
    }
}
