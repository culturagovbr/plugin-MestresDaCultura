<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use OpportunityExporter\Importer;
use Tests\Abstract\TestCase;
use Tests\Traits\UserDirector;

/**
 * As atualizações do plugin que mexem nas oportunidades do programa não mudam o formulário importado dos arquivos
 * das mestras e dos festejos.
 */
class ProgramFilesDbUpdatesTest extends TestCase
{
    use CapturesLog;
    use UserDirector;

    private function import(string $file): Opportunity
    {
        $path = dirname((new \ReflectionClass(FixedOpportunity::class))->getFileName(), 2) . "/data/{$file}";

        return (new Importer(
            onwerEntity: $this->app->auth->authenticatedUser->profile,
            data: json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR),
            dates: true,
            statusLabels: true,
            status: Opportunity::STATUS_DRAFT,
        ))->import();
    }

    /** @return array<string, \Closure> as atualizações que leem a oportunidade das mestras ou a dos festejos */
    private function programUpdates(): array
    {
        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';

        return array_filter($updates, function (\Closure $update) {
            $function = new \ReflectionFunction($update);
            $lines = array_slice(file($function->getFileName()), $function->getStartLine() - 1, $function->getEndLine() - $function->getStartLine() + 1);

            return (bool) preg_match('/\\\\(FixedOpportunity|FestivityOpportunity)\)->get\(\)/', implode('', $lines));
        });
    }

    /** @return array<string, mixed> etapas, perguntas, anexos e campos visíveis à comissão, sem os ids */
    private function form(Opportunity $opportunity): array
    {
        $conn = $this->app->conn;
        $params = ['id' => $opportunity->id];
        $steps = $conn->fetchAllKeyValue('SELECT id, name FROM registration_step WHERE opportunity_id = :id ORDER BY display_order, id', $params);
        $names = [];
        $fields = [];

        foreach ($conn->fetchAllAssociative('SELECT * FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY display_order, id', $params) as $row) {
            $names["field_{$row['id']}"] = $row['title'];
            $fields[] = $row;
        }

        $item = fn (array $row) => [
            'step' => $steps[$row['step_id']] ?? null,
            'title' => $row['title'],
            'description' => $row['description'],
            'type' => $row['field_type'] ?? 'file',
            'required' => (bool) $row['required'],
            'options' => json_decode((string) ($row['field_options'] ?? ''), true),
            'config' => json_decode((string) ($row['config'] ?? ''), true),
            'maxSize' => $row['max_size'] ?? null,
            'condition' => $row['conditional'] ? [$names[$row['conditional_field']] ?? $row['conditional_field'], $row['conditional_value']] : null,
        ];
        $files = $conn->fetchAllAssociative('SELECT * FROM registration_file_configuration WHERE opportunity_id = :id ORDER BY display_order, id', $params);
        $visible = array_keys(json_decode((string) $conn->fetchOne('SELECT avaliable_evaluation_fields FROM opportunity WHERE id = :id', $params), true) ?: []);

        return [
            'steps' => array_values($steps),
            'fields' => array_map($item, $fields),
            'files' => array_map($item, $files),
            'visible' => array_map(fn ($key) => $names[$key] ?? $key, $visible),
        ];
    }

    function testTheProgramUpdatesKeepTheImportedForms()
    {
        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = null;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = null;

        $masters = $this->import('mestres-oportunidade.json');
        $festivities = $this->import('festejos-oportunidade.json');
        $this->app->em->clear();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $masters->id;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $festivities->id;
        $this->assertNotNull((new FestivityOpportunity)->get(), 'Os festejos valem como oportunidade do programa');

        $before = [$this->form($masters), $this->form($festivities)];
        $updates = $this->programUpdates();
        $this->assertGreaterThan(10, count($updates));
        $changed = [];

        foreach ($updates as $name => $update) {
            $this->captureLog();
            $previous = [$this->form($masters), $this->form($festivities)];
            $result = $update();
            $this->app->em->clear();

            $this->assertNotFalse($result, "{$name} ficou pendente");

            if ([$this->form($masters), $this->form($festivities)] !== $previous) {
                $changed[] = $name;
            }
        }

        $this->assertSame([], $changed, 'Atualizações que mudaram o formulário importado');
        $this->assertSame($before, [$this->form($masters), $this->form($festivities)]);
    }
}
