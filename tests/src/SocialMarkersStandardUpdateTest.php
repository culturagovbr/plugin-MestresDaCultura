<?php

namespace Tests\MDC;

use MapasCulturais\Entities\Opportunity;
use MDC\Services\FestivityOpportunity;
use MDC\Services\FixedOpportunity;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\UserDirector;

/**
 * As perguntas dos marcadores sociais das mestras e dos festejos usam a lista do perfil no padrão SNIIC; deficiência e
 * comunidade viram uma pergunta só, e entra a comunidade fora da lista. Só nas duas oportunidades do programa, sem
 * mexer em respostas nem no perfil.
 */
class SocialMarkersStandardUpdateTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RunsDbUpdate;
    use UserDirector;

    private const UPDATE = 'mdc: põe os marcadores sociais das mestras e dos festejos na lista do perfil';

    private const DISABILITY = 'Você é uma pessoa com deficiência?';

    private const COMMUNITY = 'Trata-se de pessoa pertencente a povos ou comunidades tradicionais?';

    private const EXPECTED = [
        'genero' => ['Prefiro não declarar', 'Homem cisgênero', 'Mulher cisgênero', 'Homem trans', 'Mulher trans', 'Travesti', 'Não binário', 'Outro'],
        'orientacaoSexual' => ['Lésbica', 'Gay', 'Heterossexual', 'Bissexual', 'Assexual', 'Outra', 'Prefere não responder'],
        'raca' => ['Branca', 'Preta', 'Amarela', 'Parda', 'Indígena'],
        'pessoaDeficiente' => ['Não', 'Sim, Auditiva', 'Sim, Física-motora', 'Sim, Intelectual', 'Sim, Múltipla', 'Sim, Transtorno do Espectro Autista', 'Sim, Visual', 'Sim, Outra'],
    ];

    private Opportunity $masters;
    private Opportunity $festivity;
    private Opportunity $other;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->userDirector->createUser('saasSuperAdmin');
        $this->login($admin);

        $this->masters = $this->withMarkers($admin, true);
        $this->festivity = $this->withMarkers($admin, false);
        $this->other = $this->withMarkers($admin, true);
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->masters->id;
        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $this->festivity->id;
    }

    /** As perguntas com o Sim ou Não da deficiência e da comunidade, e uma etapa depois. */
    private function withMarkers($admin, bool $required): Opportunity
    {
        $opportunity = $this->opportunityBuilder
            ->reset(owner: $admin->profile, owner_entity: $admin->profile)
            ->fillRequiredProperties()
            ->save()
            ->firstPhase()
                ->setRegistrationPeriod(new Open)
                ->createStep('Marcadores', 1)
                    ->createField('secao', 'section', title: 'Marcadores Sociais')
                    ->createField('genero', 'agent-owner-field', title: 'Gênero', required: $required, options: ['Mulher cisgênero:Mulher cisgênera', 'Outro'], config: ['entityField' => 'genero'])
                    ->createField('generoOutro', 'text', title: 'Gênero', required: true, field_condition: 'genero:Outro')
                    ->createField('orientacao', 'agent-owner-field', title: 'Orientação sexual', required: $required, options: ['Panssexual', 'Outra:Outro'], config: ['entityField' => 'orientacaoSexual'])
                    ->createField('raca', 'agent-owner-field', title: 'Raça/Cor', required: $required, options: ['Preta:Pessoa preta'], config: ['entityField' => 'raca'])
                    ->createField('pcd', 'select', title: self::DISABILITY, required: $required, options: ['Sim', 'Não'])
                    ->createField('deficiencia', 'agent-owner-field', title: 'Indique o tipo de deficiência:', required: true, field_condition: 'pcd:Sim', options: ['Física-motora:Física'], config: ['entityField' => 'pessoaDeficiente'])
                    ->createField('povos', 'select', title: self::COMMUNITY, required: $required, options: ['Sim', 'Não'])
                    ->createField('comunidade', 'agent-owner-field', title: 'Indique qual povo ou comunidade tradicional pertence:', required: true, field_condition: 'povos:Sim', options: ['Quilombolas', 'Castanheiras'], config: ['entityField' => 'comunidadesTradicional'])
                ->createStep('Depois', 2)
                    ->createField('depois', 'text', title: 'Pergunta seguinte')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();

        // As perguntas em sequência, na ordem em que foram criadas.
        $this->app->conn->executeStatement(
            'UPDATE registration_field_configuration f SET display_order = o.n
               FROM (SELECT id, row_number() OVER (ORDER BY id) AS n FROM registration_field_configuration WHERE opportunity_id = :id) o
              WHERE f.id = o.id',
            ['id' => $opportunity->id]
        );

        return $opportunity;
    }

    private function id(string $name, Opportunity $opportunity): int
    {
        return (int) substr($this->opportunityBuilder->getFieldName($name, $opportunity), 6);
    }

    /** @return array<string, array> as perguntas da oportunidade, pelo id */
    private function fields(Opportunity $opportunity): array
    {
        $rows = $this->app->conn->fetchAllAssociative(
            'SELECT * FROM registration_field_configuration WHERE opportunity_id = :id ORDER BY id',
            ['id' => $opportunity->id]
        );

        return array_column($rows, null, 'id');
    }

    private function meta(string $table, int $object, string $key, string $value): void
    {
        $this->app->conn->executeStatement("INSERT INTO {$table} (id, object_id, key, value) VALUES (nextval('{$table}_id_seq'), ?, ?, ?)", [$object, $key, $value]);
    }

    /** Inscrição com as respostas do Sim ou Não e da deficiência, e o perfil do dono com a deficiência. */
    private function registration(Opportunity $opportunity): int
    {
        $registration = $this->registrationDirector->createDraftRegistrations($opportunity, 1)[0];
        $this->meta('registration_meta', $registration->id, "field_{$this->id('pcd', $opportunity)}", 'Sim');
        $this->meta('registration_meta', $registration->id, "field_{$this->id('deficiencia', $opportunity)}", '["Física-motora"]');
        $this->app->conn->executeStatement("DELETE FROM agent_meta WHERE object_id = :id AND key = 'pessoaDeficiente'", ['id' => $registration->owner->id]);
        $this->meta('agent_meta', $registration->owner->id, 'pessoaDeficiente', '["Visual"]');

        return $registration->id;
    }

    /** @return array{answers: array, profile: string} */
    private function stored(int $registration): array
    {
        $conn = $this->app->conn;

        return [
            'answers' => $conn->fetchAllKeyValue('SELECT key, value FROM registration_meta WHERE object_id = :id ORDER BY key', ['id' => $registration]),
            'profile' => $conn->fetchOne(
                "SELECT m.value FROM agent_meta m JOIN registration r ON r.agent_id = m.object_id WHERE r.id = :id AND m.key = 'pessoaDeficiente'",
                ['id' => $registration]
            ),
        ];
    }

    private function assertTheStandard(Opportunity $opportunity, bool $required): void
    {
        $fields = $this->fields($opportunity);
        $byKey = [];

        foreach ($fields as $row) {
            if ($key = json_decode((string) $row['config'], true)['entityField'] ?? null) {
                $byKey[$key] = $row;
            }
        }

        foreach (self::EXPECTED as $key => $options) {
            $this->assertSame($options, json_decode($byKey[$key]['field_options'], true), "{$key} com a lista do padrão");
        }

        $communities = json_decode($byKey['comunidadesTradicional']['field_options'], true);
        $this->assertCount(29, $communities);
        $this->assertSame('Não pertence a povos ou comunidades tradicionais.', $communities[0]);
        $this->assertContains('Comunidades quilombolas', $communities);
        $this->assertContains('Povo pomerano', $communities);
        $this->assertEmpty(array_intersect(['Quilombolas', 'Povo Pomerano', 'Castanheiras', 'Isqueiros', 'Piaçaveiros', 'Seringueiros'], $communities), 'Sem os nomes fora do padrão');

        $this->assertArrayNotHasKey($this->id('pcd', $opportunity), $fields, 'Sai o Sim ou Não da deficiência');
        $this->assertArrayNotHasKey($this->id('povos', $opportunity), $fields, 'Sai o Sim ou Não da comunidade');

        foreach (['pessoaDeficiente' => self::DISABILITY, 'comunidadesTradicional' => self::COMMUNITY] as $key => $title) {
            $row = $byKey[$key];
            $this->assertSame(
                ['title' => $title, 'required' => $required, 'conditional' => false, 'conditional_field' => null, 'conditional_value' => null],
                ['title' => $row['title'], 'required' => $row['required'], 'conditional' => $row['conditional'], 'conditional_field' => $row['conditional_field'], 'conditional_value' => $row['conditional_value']],
                "{$key} fica com a pergunta e a obrigatoriedade do Sim ou Não"
            );
        }

        $community = $byKey['comunidadesTradicional'];
        $others = $byKey['comunidadesTradicionalOutros'] ?? null;
        $this->assertNotNull($others, 'Entra a comunidade fora da lista');
        $this->assertSame(
            ['step_id' => $community['step_id'], 'display_order' => $community['display_order'] + 1, 'required' => false, 'conditional' => false, 'field_type' => 'agent-owner-field'],
            ['step_id' => $others['step_id'], 'display_order' => $others['display_order'], 'required' => $others['required'], 'conditional' => $others['conditional'], 'field_type' => $others['field_type']],
            'Logo depois da comunidade, opcional'
        );
        $this->assertGreaterThan($others['display_order'], $fields[$this->id('depois', $opportunity)]['display_order'], 'O que vem depois desce');

        $genderOther = $fields[$this->id('generoOutro', $opportunity)];
        $this->assertSame(["field_{$this->id('genero', $opportunity)}", 'Outro'], [$genderOther['conditional_field'], $genderOther['conditional_value']], 'O "Outro" do gênero segue igual');
    }

    function testOnlyTheProgramFormsChange()
    {
        $program = $this->registration($this->masters);
        $other = $this->registration($this->other);
        $before = ['program' => $this->stored($program), 'other' => $this->stored($other), 'form' => $this->fields($this->other)];

        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->masters));

        $this->assertTheStandard($this->masters, true);
        $this->assertTheStandard($this->festivity, false);
        $this->assertSame($before['form'], $this->fields($this->other), 'Outra oportunidade fica como está');
        $this->assertSame($before['program'], $this->stored($program), 'Respostas e perfil do programa ficam como estão');
        $this->assertSame($before['other'], $this->stored($other), 'Respostas e perfil de fora ficam como estão');

        $after = [$this->fields($this->masters), $this->fields($this->festivity)];
        $this->assertSame([], $this->runUpdate(self::UPDATE, $this->masters), 'Rodar de novo não reclama');
        $this->assertSame($after, [$this->fields($this->masters), $this->fields($this->festivity)], 'Rodar de novo não muda nada');
    }

    function testWithoutAnOpportunityOrAMarkerNothingChanges()
    {
        $forms = fn () => [$this->fields($this->masters), $this->fields($this->festivity), $this->fields($this->other)];
        $before = $forms();
        $updates = include dirname((new \ReflectionClass(\MDC\Plugin::class))->getFileName()) . '/db-updates.php';
        $festivity = $this->app->config[FestivityOpportunity::CONFIG_KEY];

        unset($this->app->config[FestivityOpportunity::CONFIG_KEY]);
        $this->assertFalse($updates[self::UPDATE](), 'Sem os festejos, fica pendente');
        $this->assertSame($before, $forms());

        $this->app->config[FestivityOpportunity::CONFIG_KEY] = $festivity;
        $this->app->conn->delete('registration_field_configuration', ['id' => $this->id('raca', $this->festivity)]);
        $before = $forms();
        $log = $this->captureLog();

        $this->assertFalse($updates[self::UPDATE](), 'Sem um marcador, fica pendente');
        $this->assertSame($before, $forms(), 'Nem as mestras mudam');
        $this->assertStringContainsString('raca', implode("\n", array_map(fn ($record) => $record['message'], $log->getRecords())));
    }

    function testAYesOrNoWithOtherQuestionsStays()
    {
        $this->app->conn->update(
            'registration_field_configuration',
            ['conditional' => 'true', 'conditional_field' => "field_{$this->id('povos', $this->masters)}", 'conditional_value' => 'Sim'],
            ['id' => $this->id('depois', $this->masters)]
        );
        $before = [$this->fields($this->masters), $this->fields($this->festivity)];

        $this->assertSame(
            ["mdc: o Sim ou Não do marcador social comunidadesTradicional tem condição ou outras perguntas na oportunidade {$this->masters->id}"],
            $this->runUpdate(self::UPDATE, $this->masters)
        );
        $this->assertSame($before, [$this->fields($this->masters), $this->fields($this->festivity)], 'Nada muda');
    }

    function testAYesOrNoWithItsOwnConditionStays()
    {
        $this->app->conn->update(
            'registration_field_configuration',
            ['conditional' => 'true', 'conditional_field' => "field_{$this->id('raca', $this->festivity)}", 'conditional_value' => 'Preta'],
            ['id' => $this->id('pcd', $this->festivity)]
        );
        $before = [$this->fields($this->masters), $this->fields($this->festivity)];

        $this->assertSame(
            ["mdc: o Sim ou Não do marcador social pessoaDeficiente tem condição ou outras perguntas na oportunidade {$this->festivity->id}"],
            $this->runUpdate(self::UPDATE, $this->masters)
        );
        $this->assertSame($before, [$this->fields($this->masters), $this->fields($this->festivity)], 'Nada muda');
    }
}
