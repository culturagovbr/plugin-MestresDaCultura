<?php

namespace Tests\MDC;

use MapasCulturais\Entities\MetaList;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\Registration;
use MDC\Services\ActingField;
use MDC\Services\AddressRegion;
use MDC\Services\ApprovedVersion;
use MDC\Services\MasterAddress;
use MDC\Services\FixedOpportunity;
use MDC\Services\MasterPortfolio;
use MDC\Services\MasterPublicData;
use MDC\Services\ProgramSeal;
use Tests\Abstract\TestCase;
use Tests\Builders\PhasePeriods\Open;
use Tests\Builders\SealBuilder;
use Tests\Traits\OpportunityBuilder;
use Tests\Traits\RegistrationDirector;
use Tests\Traits\RequestFactory;
use Tests\Traits\UserDirector;

/**
 * O portfólio da mestra: só a conta dona do cadastro aprovado gera, com as perguntas listadas e sem os dados privados.
 */
class MasterPortfolioTest extends TestCase
{
    use CapturesLog;
    use OpportunityBuilder;
    use RegistrationDirector;
    use RequestFactory;
    use RunsDbUpdate;
    use UserDirector;

    private const CONTACTS_UPDATE = 'mdc: põe o contato privado antes do aceite do público';

    private const STATE = 'Você já foi premiado(a) em algum edital promovido pelo seu Estado/Distrito Federal?';
    private const CITY = 'Você já foi premiado(a) em algum edital promovido pelo seu Município?';

    private const PRIVATE_VALUES = ['1960-05-04', 'Segredo da raça', 'privado@example.com', '(88) 98888-7777', 'Benefício sigiloso', 'Pergunta nova respondida', 'ID-DO-PAINEL', 'Pergunta sem seção', 'Segunda descrição'];

    // Os dados privados do agente.
    private const PRIVATE_AGENT = ['nomeCompleto' => 'Joaquina Nome Civil', 'dataDeNascimento' => '1961-06-05', 'genero' => 'Gênero sigiloso', 'orientacaoSexual' => 'Orientação sigilosa', 'raca' => 'Raça sigilosa', 'emailPrivado' => 'agente-privado@example.com', 'telefone1' => '(88) 97777-6666', 'cpf' => '529.982.247-25'];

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
                ->createStep('Etapa 1', 1)
                    ->createField('secao1', 'section', title: 'Dados Pessoais')
                    ->createField('nascimento', 'text', title: 'Data de Nascimento')
                    ->createField('aceiteEmail', 'checkbox', title: 'Aceito que meu e-mail fique disponível ao público')
                    ->createField('email', 'agent-owner-field', title: 'E-mail (público)', field_condition: 'aceiteEmail:1', config: ['entityField' => 'emailPublico'])
                    ->createField('emailPrivado', 'text', title: 'E-mail (privado)')
                    ->createField('aceiteTelefone', 'checkbox', title: 'Aceito que meu telefone fique disponível ao público')
                    ->createField('telefone', 'agent-owner-field', title: 'Telefone (público)', field_condition: 'aceiteTelefone:1', config: ['entityField' => 'telefonePublico'])
                    ->createField('cidade', 'municipio', title: 'Qual Cidade você vive?', config: [AddressRegion::MARK => MasterAddress::CITY])
                    ->createField('raca', 'text', title: 'Raça/Cor')
                ->createStep('Etapa 2', 2)
                    ->createField('secao2', 'section', title: 'Reconhecimento pela comunidade')
                    ->createField('reconhecida', 'select', title: 'Você tem reconhecimento formal pela sua comunidade como mestre/mestra?', options: ['Sim', 'Não'])
                    ->createField('anos', 'number', title: 'Há quantos anos é reconhecido(a)?', field_condition: 'reconhecida:Sim')
                    ->createField('nova', 'text', title: 'Pergunta nova')
                    ->createField('secao3', 'section', title: 'Notório saber')
                    ->createField('notorio', 'select', title: 'Já foi titulado(a) ou certificado(a) com notório saber?', options: ['Sim', 'Não'])
                    ->createField('notorioTexto', 'text', title: 'Qual o nome da Instituição de Ensino Superior que o/a titulou ou certificou com o Notório Saber?', field_condition: 'notorio:Sim')
                    ->createField('notorioData', 'date', title: 'Informe a data da sua titulação ou certificação.', field_condition: 'notorio:Sim')
                    ->createField('notorioOutro', 'text', title: 'Qual o nome da Instituição de Ensino Superior que o/a titulou ou certificou com o Notório Saber?')
                ->createStep('Etapa 3', 3)
                    ->createField('secao4', 'section', title: 'Premiações')
                    ->createField('id', 'text', title: 'Informe o seu ID')
                    ->createField('estado', 'select', title: self::STATE, options: ['Sim', 'Não'])
                    ->createField('estadoEdital', 'text', title: 'Qual o nome e ano do edital?', field_condition: 'estado:Sim')
                    ->createField('municipio', 'select', title: self::CITY, options: ['Sim', 'Não'])
                    ->createField('municipioEdital', 'text', title: 'Qual o nome e ano do edital?', field_condition: 'municipio:Sim')
                    ->createField('secao5', 'section', title: 'Benefícios')
                    ->createField('beneficio', 'text', title: 'Qual tipo?')
                ->createStep('Etapa 4', 4)
                    ->createField('semSecao', 'text', title: 'Qual o nome do grupo/coletivo cultural?')
                    ->createField('atuacao', ActingField::SLUG, title: 'Atuação Cultural')
                    ->createField('secao6', 'section', title: 'Festejo popular')
                    ->createField('festejo', 'select', title: 'Você organiza algum festejo popular?', options: ['Sim', 'Não'])
                    ->createField('festejoNome', 'text', title: 'Qual o nome do festejo popular?', field_condition: 'festejo:Sim')
                    ->createField('festejoAnos', 'number', title: 'Há quantos anos você realiza o festejo?', field_condition: 'festejo:Sim')
                    ->createField('festejoPais', 'select', title: 'Onde acontece?', field_condition: 'festejo:Sim', options: ['Brasil', 'Outro país'])
                    ->createField('festejoLugar', 'municipio', title: 'Estado e cidade', field_condition: 'festejoPais:Brasil')
                    ->createField('festejoFora', 'text', title: 'Informe o país e a cidade', field_condition: 'festejoPais:Outro país')
                ->done()
            ->save()
            ->refresh()
            ->getInstance();
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->opportunity->id;
        MasterPortfolio::markTheQuestions($this->opportunity);
        array_map(fn ($field) => $this->app->em->refresh($field), $this->opportunity->registrationFieldConfigurations);

        $seal = (new SealBuilder)->reset($admin->profile)->fillRequiredProperties()->save()->getInstance();
        $this->app->config[ProgramSeal::CONFIG_KEY] = $seal->id;
    }

    // Cadastro aprovado, com o selo, e a conta dona logada.
    private function approved(array $answers = []): Registration
    {
        $registration = $this->registrationDirector->createDraftRegistrations($this->opportunity, 1)[0];
        $registration->opportunity->registerRegistrationMetadata();
        $registration->registerFieldsMetadata();
        $agent = $registration->owner;

        $this->app->disableAccessControl();
        $agent->{MasterPublicData::KNOWN_AS} = 'Mestra Joaquina do Barro';
        $agent->longDescription = "Modela o barro {{ 7 * 7 }} <script>alert(1)</script>.";
        $agent->instagram = 'joaquinadobarro';

        foreach (self::PRIVATE_AGENT as $key => $value) {
            $agent->$key = $value;
        }

        $agent->save(true);

        foreach ([['videos', 'Minha história', 'https://example.com/video'], ['links', 'Ruim', 'javascript:alert(1)']] as [$group, $title, $value]) {
            $link = new MetaList;
            $link->owner = $agent;
            $link->group = $group;
            $link->title = $title;
            $link->value = $value;
            $link->save(true);
        }

        $conn = $this->app->em->getConnection();
        $saberes = (int) $conn->fetchOne("SELECT id FROM mdc_tree_node WHERE tree = 'atuacao' AND parent_id IS NULL AND name = 'Saberes e Ofícios' AND status > 0");
        $artesanato = (int) $conn->fetchOne('SELECT id FROM mdc_tree_node WHERE parent_id = ? AND name = ? AND status > 0', [$saberes, 'Artesanato']);

        $answers += [
            'nascimento' => self::PRIVATE_VALUES[0], 'raca' => self::PRIVATE_VALUES[1], 'emailPrivado' => self::PRIVATE_VALUES[2],
            'semSecao' => self::PRIVATE_VALUES[7], 'notorioOutro' => '', 'beneficio' => self::PRIVATE_VALUES[4], 'nova' => self::PRIVATE_VALUES[5], 'id' => self::PRIVATE_VALUES[6],
            'cidade' => 'Cunha, SP', 'reconhecida' => 'Sim', 'anos' => 30, 'notorio' => 'Não', 'notorioTexto' => 'Texto que não vale',
            'estado' => 'Sim', 'estadoEdital' => 'Mestres do Ceará 2019', 'municipio' => 'Sim', 'municipioEdital' => 'Saberes de Cunha 2021',
            'aceiteEmail' => true, 'email' => 'publico@example.com', 'aceiteTelefone' => false, 'telefone' => self::PRIVATE_VALUES[3],
            'festejo' => 'Sim', 'festejoNome' => 'Festa do 13 de Maio', 'festejoAnos' => 35, 'festejoPais' => 'Brasil', 'festejoLugar' => 'Cunha, SP', 'festejoFora' => 'Portugal, Lisboa',
            'atuacao' => ['nodes' => [['id' => $saberes, 'parent' => null, 'name' => 'Saberes e Ofícios'], ['id' => $artesanato, 'parent' => $saberes, 'name' => 'Artesanato']], 'others' => [['parent' => $saberes, 'text' => 'Outro livre']], 'more' => [['at' => "n{$saberes}.t", 'text' => 'Bilro']]],
        ];

        foreach ($answers as $identifier => $value) {
            $registration->{$this->opportunityBuilder->getFieldName($identifier)} = $value;
        }

        $registration->save(true);
        $agent->createSealRelation($this->app->repo('Seal')->find($this->app->config[ProgramSeal::CONFIG_KEY]), true, true);
        $this->app->enableAccessControl();

        // Aprovada sem passar pelos ganchos da aprovação.
        $this->app->conn->executeStatement('UPDATE registration SET status = 10 WHERE id = :id', ['id' => $registration->id]);
        $id = $registration->id;
        $this->app->em->clear();
        $registration = $this->app->repo('Registration')->find($id);
        $this->login($registration->owner->user);

        return $registration;
    }

    private function open(int $id, string $page = 'portfolio'): array
    {
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('mdc', $page, [$id]), false);

        return [$this->app->response->getStatusCode(), (string) $this->app->response->getBody()];
    }

    function testTheOwnerOfTheApprovedRegistrationGetsTheWholePortfolio()
    {
        $registration = $this->approved();
        $portfolio = (new MasterPortfolio)->of($this->app->user, $registration);

        $this->assertSame(['Mestra Joaquina do Barro', 'Cunha, SP'], [$portfolio['name'], $portfolio['city']]);
        $this->assertSame(['Saberes e Ofícios' => ['Artesanato', 'Outro livre', 'Bilro']], $portfolio['acting'], 'Os textos escritos entram');
        $this->assertSame([
            ['title' => 'Reconhecimento pela comunidade', 'lines' => ['Reconhecimento formal da comunidade há 30 anos.']],
            ['title' => 'Prêmios', 'lines' => ['Mestres do Ceará 2019', 'Saberes de Cunha 2021 (município)']],
            ['title' => 'Festejos', 'lines' => ['Festa do 13 de Maio (Cunha, SP), realiza há 35 anos']],
        ], $portfolio['milestones'], 'Cada edital no prêmio dele, e só os blocos com resposta');
        $this->assertSame(['publico@example.com'], $portfolio['contacts'], 'Só o contato aceito');
        $this->assertSame([['title' => 'Minha história', 'url' => 'https://example.com/video']], $portfolio['links'], 'Só endereços http');
        $this->assertSame(['Instagram' => 'joaquinadobarro'], $portfolio['networks']);
    }

    function testTheProfileGoesOnlyInTheQrCode()
    {
        $registration = $this->approved();
        [, $body] = $this->open($registration->id);
        $sheets = substr($body, (int) strpos($body, 'mdc-portfolio__sheets'));
        $sheets = substr($sheets, 0, (int) strpos($sheets, '<main-footer'));

        $this->assertStringContainsString('<mdc-portfolio-pages profile-url="' . htmlspecialchars($registration->owner->singleUrl, ENT_QUOTES) . '"', $body, 'O QR code leva ao perfil');
        $this->assertStringContainsString('mdc-portfolio__qrcode', $sheets, 'O QR code vai na folha "Quem é"');
        $this->assertStringNotContainsString('Perfil completo e atualizado em', $sheets, 'O endereço do perfil sai do rodapé');
        $this->assertStringContainsString('barra-assinaturas', $sheets, 'O rodapé é a régua de logos');
    }

    function testNoPrivateDataNorUnlistedQuestionGoesOut()
    {
        $registration = $this->approved();
        [$status, $body] = $this->open($registration->id);
        $sheets = substr($body, (int) strpos($body, 'mdc-portfolio__sheets'));

        $this->assertSame(200, $status);
        $this->assertStringContainsString('<main-footer', $body);

        // A folha termina antes do rodapé da página.
        $sheets = substr($sheets, 0, (int) strpos($sheets, '<main-footer'));

        $this->assertSame('Outro livre', $registration->{$this->opportunityBuilder->getFieldName('atuacao')}['others'][0]['text'] ?? null, 'O "Outro" está gravado');

        foreach ([...self::PRIVATE_VALUES, ...self::PRIVATE_AGENT, 'Texto que não vale', 'javascript:'] as $private) {
            $this->assertStringNotContainsString($private, $sheets);
        }

        $this->assertStringContainsString('<div v-pre class="mdc-portfolio__sheets">', $body, 'O texto da pessoa não passa pelo Vue');
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $sheets);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $sheets);
    }

    function testTheOwnerAndTheManagementOpenIt()
    {
        $registration = $this->approved();
        $id = $registration->id;

        foreach (['saasSuperAdmin', 'admin'] as $role) {
            $this->login($this->userDirector->createUser($role));
            $this->assertSame('Mestra Joaquina do Barro', (new MasterPortfolio)->of($this->app->user, $this->app->repo('Registration')->find($id))['name'] ?? null, "A gestão ({$role}) gera o da pessoa");
            $this->assertSame(200, $this->open($id)[0], "A gestão ({$role}) abre");
            $this->assertSame(404, $this->open($id, 'idCard')[0], "A gestão ({$role}) não abre a carteirinha");
        }

        $this->login($this->userDirector->createUser());
        $this->assertNull((new MasterPortfolio)->of($this->app->user, $this->app->repo('Registration')->find($id)), 'Outra conta não gera');
        $this->assertSame(404, $this->open($id)[0], 'Outra conta não abre');

        $this->logout();
        [$status, $body] = $this->open($id);
        $this->assertSame(401, $status, 'Visitante precisa entrar');
        $this->assertStringNotContainsString('Joaquina do Barro', $body);
    }

    function testWithoutTheApprovalOrTheSealItCloses()
    {
        $registration = $this->approved();
        $id = $registration->id;
        $owner = $registration->owner->user->id;
        $this->assertSame(200, $this->open($id)[0]);
        $this->assertSame(404, $this->open(9999999999)[0], 'Número fora do banco');

        foreach ([Registration::STATUS_DRAFT, Registration::STATUS_SENT, Registration::STATUS_NOTAPPROVED] as $status) {
            $this->app->conn->executeStatement('UPDATE registration SET status = :status WHERE id = :id', ['status' => $status, 'id' => $id]);
            $this->app->em->clear();
            $this->login($this->app->repo('User')->find($owner));
            $this->assertSame(404, $this->open($id)[0], "Situação {$status}");
        }

        $this->app->conn->executeStatement('UPDATE registration SET status = 10 WHERE id = :id', ['id' => $id]);
        $this->app->conn->executeStatement('DELETE FROM seal_relation');
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($owner));
        $this->assertSame(404, $this->open($id)[0], 'Sem o selo');
    }

    function testARegistrationOfAnotherOpportunityHasNoPortfolio()
    {
        $registration = $this->approved();
        $owner = $registration->owner->user->id;
        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->config[FixedOpportunity::CONFIG_KEY] = $this->opportunityBuilder->reset(owner: $this->app->user->profile, owner_entity: $this->app->user->profile)->fillRequiredProperties()->save()->getInstance()->id;
        $this->login($this->app->repo('User')->find($owner));

        $this->assertNull((new MasterPortfolio)->of($this->app->user, $registration));
    }

    function testTheCertificateShowsTheMasterOnTheNetworkArtToAnyone()
    {
        $registration = $this->approved();
        $agent = $registration->owner;
        $relation = (new ProgramSeal)->relationOfAgent($agent);
        $this->app->conn->executeStatement('UPDATE seal_relation SET create_timestamp = ? WHERE id = ?', ['2026-01-15 10:30:00', $relation->id]);
        $this->app->em->clear();
        $this->logout();

        $this->app->reset();
        $this->app->run($this->requestFactory->GET('seal', 'sealRelation', [$relation->id]), false);
        $body = (string) $this->app->response->getBody();
        $certificate = substr($body, (int) strpos($body, 'mdc-certificate__sheet'));

        $this->assertSame(200, $this->app->response->getStatusCode());
        $this->assertStringContainsString('<vue-qrcode value="' . htmlspecialchars($agent->singleUrl, ENT_QUOTES) . '"', $certificate, 'O QR code leva ao perfil');

        foreach (['Mestra Joaquina do Barro', 'Joaquina Nome Civil', 'ID: ' . $agent->id, 'Cunha, SP', 'mdc-certificate__value--issued">15/01/2026'] as $value) {
            $this->assertStringContainsString($value, $certificate);
        }

        $this->assertStringNotContainsString(self::PRIVATE_AGENT['cpf'], $certificate, 'O certificado não mostra o CPF');
    }

    // O nome e o nome completo saem inteiros, na faixa de tamanho do comprimento deles.
    function testTheCertificateFitsLongNames()
    {
        $registration = $this->approved();
        $agent = $registration->owner;
        $relation = (new ProgramSeal)->relationOfAgent($agent);
        $cases = [
            [str_repeat('M', 34), str_repeat('N', 45), 'mdc-certificate__name"', 'mdc-certificate__full-name"'],
            [str_repeat('M', 35), str_repeat('N', 46), 'mdc-certificate__name mdc-certificate__name--long"', 'mdc-certificate__full-name mdc-certificate__full-name--long"'],
            [str_repeat('Ç', 49), str_repeat('Ç', 56), 'mdc-certificate__name mdc-certificate__name--longest"', 'mdc-certificate__full-name mdc-certificate__full-name--longer"'],
            [str_repeat('Ã', 255), str_repeat('Ã', 135), 'mdc-certificate__name mdc-certificate__name--max"', 'mdc-certificate__full-name mdc-certificate__full-name--max"'],
        ];

        foreach ($cases as [$name, $fullName, $nameClass, $fullNameClass]) {
            $this->app->disableAccessControl();
            $agent->{MasterPublicData::KNOWN_AS} = $name;
            $agent->nomeCompleto = $fullName;
            $agent->save(true);
            $this->app->enableAccessControl();
            $this->app->em->clear();
            $this->logout();

            $this->app->reset();
            $this->app->run($this->requestFactory->GET('seal', 'sealRelation', [$relation->id]), false);
            $body = (string) $this->app->response->getBody();

            $this->assertStringContainsString("{$nameClass}>{$name}</h1>", $body);
            $this->assertStringContainsString("{$fullNameClass}>{$fullName}</p>", $body);
            $agent = $this->app->repo('Agent')->find($agent->id);
        }
    }

    function testTheCardIsIssuedOnTheLastApproval()
    {
        $registration = $this->approved();
        $this->app->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)",
            ['id' => $registration->id, 'key' => ApprovedVersion::MASTER, 'value' => json_encode(['evaluatedAt' => '2026-01-15 10:30:00', 'answers' => [], 'files' => []])]
        );
        ApprovedVersion::forget($registration->id);

        $card = (new MasterPortfolio)->cardOf($this->app->user, $registration);

        $this->assertSame(['15/01/2026', '15/01/2028'], [$card['issuedAt'], $card['validUntil']]);
    }

    function testTheCardShowsTheActivitiesThatFitAndCountsTheRest()
    {
        $this->assertSame('Benzedeira · Rezadeira · Parteira e mais 2', MasterPortfolio::cardActivities(['Benzedeira', 'Rezadeira', 'Parteira', 'Contadora de histórias', 'Raizeira']));
        $this->assertSame('Bruacas · Carpintarias', MasterPortfolio::cardActivities(['Bruacas', 'Carpintarias']));
        $this->assertSame('Construção de embarcações · Enxaimel · Tocador', MasterPortfolio::cardActivities(['Construção de embarcações', 'Enxaimel', 'Tocador']));
        $this->assertSame('Uma atividade de nome bem comprido que passa da faixa e mais 1', MasterPortfolio::cardActivities(['Uma atividade de nome bem comprido que passa da faixa', 'Outra']), 'A primeira entra sempre');
        $this->assertSame('', MasterPortfolio::cardActivities([]));
    }

    function testTheContactFollowsTheAcceptance()
    {
        $registration = $this->approved(['aceiteEmail' => false, 'aceiteTelefone' => true]);
        $this->assertSame([self::PRIVATE_VALUES[3]], (new MasterPortfolio)->of($this->app->user, $registration)['contacts'], 'Só o telefone, o aceito');

        // Com a condição trocada, a caixa desmarcada mostra o campo, mas não o contato.
        $field = $this->opportunityBuilder->getFieldName('email');
        $this->app->conn->executeStatement('UPDATE registration_field_configuration SET conditional_value = :value WHERE id = :id', ['value' => '0', 'id' => (int) substr($field, 6)]);
        $this->app->em->clear();
        $this->login($this->app->repo('User')->find($registration->owner->user->id));

        $this->assertSame([self::PRIVATE_VALUES[3]], (new MasterPortfolio)->of($this->app->user, $this->app->repo('Registration')->find($registration->id))['contacts']);
    }

    function testTheListedAnswersOfTheTrajectory()
    {
        $registration = $this->approved(['reconhecida' => 'Não', 'estado' => 'Não', 'municipio' => 'Não', 'festejo' => 'Não', 'notorio' => 'Sim', 'notorioTexto' => 'Universidade Federal do Oeste – UFOE', 'notorioData' => '2020-05-10', 'notorioOutro' => 'Segunda descrição']);

        $this->assertSame(
            [['title' => 'Notório saber', 'lines' => ['Título ou certificado de notório saber.', 'Universidade Federal do Oeste – UFOE', 'Em 10/05/2020.']]],
            (new MasterPortfolio)->of($this->app->user, $registration)['milestones'],
            'Só o que foi respondido com "Sim", e a primeira pergunta de título repetido'
        );
    }

    function testThePrivateContactMovesBeforeTheConsent()
    {
        $id = fn (string $name) => (int) substr($this->opportunityBuilder->getFieldName($name), 6);
        $this->app->conn->executeStatement(
            "UPDATE registration_field_configuration SET field_type = 'agent-owner-field', config = :config WHERE id = :id",
            ['id' => $id('emailPrivado'), 'config' => json_encode(['entityField' => 'emailPrivado'])]
        );
        // A ordem do formulário: o público antes do privado.
        foreach (['aceiteEmail', 'email', 'emailPrivado', 'aceiteTelefone', 'telefone'] as $position => $name) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $position + 1, 'id' => $id($name)]);
        }
        $refresh = fn () => array_map(fn ($field) => $this->app->em->refresh($field), $this->opportunity->registrationFieldConfigurations);
        $order = fn () => array_map('intval', $this->app->conn->fetchFirstColumn(
            'SELECT id FROM registration_field_configuration WHERE id IN (:ids) ORDER BY display_order',
            ['ids' => array_map($id, ['aceiteEmail', 'email', 'emailPrivado', 'aceiteTelefone', 'telefone'])],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        ));
        $expected = array_map($id, ['emailPrivado', 'aceiteEmail', 'email', 'aceiteTelefone', 'telefone']);

        $refresh();
        $this->assertSame(['mdc: contato não reordenado: telefonePublico'], $this->runUpdate(self::CONTACTS_UPDATE, $this->opportunity), 'Sem o telefone privado, nada se move nele');
        $this->assertSame($expected, $order());

        $refresh();
        $this->runUpdate(self::CONTACTS_UPDATE, $this->opportunity);
        $this->assertSame($expected, $order(), 'Rodar de novo não muda a ordem');
    }

    function testAContactWithAnotherItemInTheMiddleStaysAsItIs()
    {
        $id = fn (string $name) => (int) substr($this->opportunityBuilder->getFieldName($name), 6);
        $this->app->conn->executeStatement(
            "UPDATE registration_field_configuration SET field_type = 'agent-owner-field', config = :config WHERE id = :id",
            ['id' => $id('emailPrivado'), 'config' => json_encode(['entityField' => 'emailPrivado'])]
        );
        // A raça entre o e-mail público e o privado.
        foreach (['aceiteEmail', 'email', 'raca', 'emailPrivado'] as $position => $name) {
            $this->app->conn->executeStatement('UPDATE registration_field_configuration SET display_order = :order WHERE id = :id', ['order' => $position + 1, 'id' => $id($name)]);
        }
        array_map(fn ($field) => $this->app->em->refresh($field), $this->opportunity->registrationFieldConfigurations);

        $this->assertContains('mdc: contato não reordenado: emailPublico', $this->runUpdate(self::CONTACTS_UPDATE, $this->opportunity));
        $this->assertSame([1, 2, 3, 4], array_map(
            fn ($name) => (int) $this->app->conn->fetchOne('SELECT display_order FROM registration_field_configuration WHERE id = :id', ['id' => $id($name)]),
            ['aceiteEmail', 'email', 'raca', 'emailPrivado']
        ), 'Nada se move');
    }

    function testARenamedOrMovedQuestionStaysInThePortfolioAndMarkingRunsOnce()
    {
        $field = (int) substr($this->opportunityBuilder->getFieldName('anos'), 6);
        $section = (int) substr($this->opportunityBuilder->getFieldName('secao2'), 6);
        $this->app->conn->executeStatement('UPDATE registration_field_configuration SET title = :title WHERE id IN (:a, :b)', ['title' => 'Novo título', 'a' => $field, 'b' => $section]);
        array_map(fn ($field) => $this->app->em->refresh($field), $this->opportunity->registrationFieldConfigurations);

        $this->assertNotContains('recognizedYears', MasterPortfolio::markTheQuestions($this->opportunity), 'A marca já gravada fica');
        $registration = $this->approved();

        $this->assertSame(
            ['title' => 'Reconhecimento pela comunidade', 'lines' => ['Reconhecimento formal da comunidade há 30 anos.']],
            (new MasterPortfolio)->of($this->app->user, $registration)['milestones'][0],
            'Renomeada, a pergunta segue no portfólio'
        );
    }

    function testTheNoticeOfTheApprovedRegistrationLeadsToThePortfolio()
    {
        $registration = $this->approved();
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'view', [$registration->id]), false);

        $body = (string) $this->app->response->getBody();
        $this->assertStringContainsString('portfolioUrl', $body);
        $this->assertStringNotContainsString('cardUrl', $body, 'Sem a carteirinha');
        $this->login($registration->owner->user);
        $this->assertSame(404, $this->open($registration->id, 'idCard')[0], 'A dona não abre a carteirinha');
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'view', [$registration->id]), false);

        $this->login($this->userDirector->createUser('saasSuperAdmin'));
        $this->app->reset();
        $this->app->run($this->requestFactory->GET('registration', 'view', [$registration->id]), false);
        $this->assertStringContainsString('portfolioUrl', (string) $this->app->response->getBody(), 'A gestão também gera');
    }
}
