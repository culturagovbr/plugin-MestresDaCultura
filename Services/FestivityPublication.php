<?php

namespace MDC\Services;

use Doctrine\DBAL\ArrayParameterType;
use MapasCulturais\App;
use MapasCulturais\Entities\Event;
use MapasCulturais\Entities\Notification;
use MapasCulturais\Entities\Registration;
use MapasCulturais\Entities\RegistrationEvaluation;
use MapasCulturais\Entities\RegistrationFieldConfiguration;
use MapasCulturais\i;
use MDC\Entities\Node;

/**
 * O evento do festejo segue a inscrição: aprovada, publicado do mesmo dono no subsite do programa, escrito da versão
 * aprovada guardada na inscrição; fora de aprovada, em rascunho; excluída, na lixeira. Os dois apontam um para o outro.
 */
class FestivityPublication
{
    // Na configuração do campo da inscrição, a chave do evento que ele preenche.
    const EVENT_KEY = 'mdcEventKey';

    // Cada chave do evento que um campo pode preencher e os tipos de campo que ela recebe; CNPJ e aceite são privados.
    const EVENT_KEYS = [
        'name' => ['text'],
        'longDescription' => ['textarea'],
        FestivityFields::FIRST_YEAR => ['number'],
        FestivityFields::EDITIONS => ['number'],
        FestivityFields::SIZE => ['select'],
        FestivityFields::VENUE => ['select'],
        FestivityFields::TERRITORY => ['select'],
        FestivityFields::LAW => ['select'],
        FestivityFields::CULTURE_POINT => ['select'],
        FestivityFields::CULTURE_POINT_NAME => ['text'],
        FestivityFields::PRODUCER => ['select'],
        FestivityFields::INSTITUTION => ['text'],
        FestivityFields::INSTITUTION_IS_POINT => ['select'],
        FestivityFields::HAS_ACCESSIBILITY => ['select'],
        FestivityFields::HAS_SHELTER => ['select'],
        FestivityFields::WITH_MASTERS => ['select'],
        FestivityFields::PUBLIC_EMAIL => ['email'],
        FestivityFields::PUBLIC_PHONE => ['brPhone'],
        'mdcFestejoRouanet' => ['select'],
        'mdcFestejoRouanetAnos' => [FestivityYearsField::SLUG],
        'mdcFestejoPnab' => ['select'],
        'mdcFestejoPnabAnos' => [FestivityYearsField::SLUG],
        'mdcFestejoIncentivoLocal' => ['select'],
        'mdcFestejoIncentivoLocalAnos' => [FestivityYearsField::SLUG],
        'mdcFestejoOutrasFontes' => ['select'],
        'mdcFestejoOutrasFontesAnos' => [FestivityYearsField::SLUG],
        FestivityFields::CNPJ => ['cnpj'],
        FestivityFields::CONSENT => ['checkbox'],
        'instagram' => ['text'],
        'twitter' => ['text'],
        'facebook' => ['text'],
        'vimeo' => ['text'],
        'youtube' => ['text'],
        'linkedin' => ['text'],
        'spotify' => ['text'],
        'pinterest' => ['text'],
        'tiktok' => ['text'],
        'fediverso' => ['text'],
    ];

    // Os tipos de campo próprios que levam a resposta ao evento, cada um nas chaves fixas dele.
    const COPIED_FIELD_TYPES = [
        FestivityClassificationField::SLUG => FestivityClassificationField::class,
        FestivityEconomyField::SLUG => FestivityEconomyField::class,
        FestivityAccessibilityField::SLUG => FestivityAccessibilityField::class,
        FestivityShelterField::SLUG => FestivityShelterField::class,
        FestivityPeriodField::SLUG => FestivityPeriodField::class,
        FestivityMastersField::SLUG => FestivityMastersField::class,
    ];

    // Festejos por lote no recálculo das cópias.
    const REFRESH_CHUNK = 100;

    // O tamanho da coluna do nome do evento.
    const NAME_LIMIT = 255;

    const EVENT = 'mdcFestejoEvento';
    const REGISTRATION = 'mdcFestejoInscricao';

    // No evento, os links e vídeos que a publicação criou, por id, como ela os gravou.
    const LINKS = 'mdcFestejoLinks';

    // A situação da publicação na inscrição; fora dos metadados, lida e gravada só por SQL.
    const STATE = 'mdcFestejoPublicacao';

    /** @return array<string, array> os metadados privados da inscrição */
    static function registrationMetadata(): array
    {
        return [
            self::EVENT => ['label' => i::__('Evento do festejo'), 'type' => 'integer', 'private' => true],
        ];
    }

    /** @return ?array{situacao: string, passo?: string, em: string} a situação da publicação; sem publicação, null */
    static function stateOf(int $registrationId): ?array
    {
        $stored = App::i()->conn->fetchOne(
            'SELECT value FROM registration_meta WHERE object_id = :id AND key = :key',
            ['id' => $registrationId, 'key' => self::STATE]
        );
        $state = json_decode((string) $stored, true);

        return is_array($state) ? $state : null;
    }

    /**
     * Marca "publicada" e avisada a inscrição aprovada com o festejo no ar, a versão guardada e sem situação; devolve
     * quantas marcou ou, sem a oportunidade dos festejos, null.
     */
    static function markExistingPublications(): ?int
    {
        $opportunity = (new FestivityOpportunity)->get();

        if (!$opportunity) {
            return null;
        }

        $conn = App::i()->conn;
        $ids = array_map('intval', $conn->fetchFirstColumn(
            'SELECT r.id FROM registration r
               JOIN registration_meta v ON v.object_id = r.id AND v.key = :approved
              WHERE r.opportunity_id = :opportunity AND r.status = :status
                AND NOT EXISTS (SELECT 1 FROM registration_meta s WHERE s.object_id = r.id AND s.key = :state)',
            ['approved' => ApprovedVersion::FESTIVITY, 'opportunity' => $opportunity->id, 'status' => Registration::STATUS_APPROVED, 'state' => self::STATE]
        ));
        $published = array_keys(self::publishedEventsOf($ids));

        return $published ? $conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value)
             SELECT nextval('registration_meta_id_seq'), id, :key, :value FROM unnest(CAST(:ids AS int[])) AS id
             ON CONFLICT (object_id, key) DO NOTHING",
            [
                'key' => self::STATE,
                'value' => json_encode(['situacao' => 'publicada', 'avisado' => true, 'em' => date('Y-m-d H:i:s')], JSON_THROW_ON_ERROR),
                'ids' => '{' . implode(',', array_map('intval', $published)) . '}',
            ]
        ) : 0;
    }

    /**
     * @param int[] $registrationIds
     * @return array<int, array> inscrição => situação da publicação, só das que têm situação
     */
    static function statesOf(array $registrationIds): array
    {
        $rows = $registrationIds ? App::i()->conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :key AND object_id IN (:ids)',
            ['key' => self::STATE, 'ids' => array_map('intval', $registrationIds)],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        ) : [];

        return array_filter(array_map(fn ($value) => json_decode((string) $value, true), $rows), 'is_array');
    }

    /**
     * Refaz a publicação que falhou, com a inscrição relida do banco dentro da trava; já publicada, só devolve a
     * situação. A saída do ar refeita devolve "fora".
     *
     * @return ?array{situacao: string, texto: string} a situação depois; sem falha nem publicação, null
     */
    function republish(Registration $registration): ?array
    {
        $app = App::i();
        $lock = "hashtext('mdc.festivityPublication'), :id";
        $app->conn->executeQuery("SELECT pg_advisory_lock({$lock})", ['id' => $registration->id]);

        try {
            $app->em->refresh($registration);
            $state = self::stateOf($registration->id);

            if (($state['situacao'] ?? null) !== 'falhou') {
                return self::view($state);
            }

            $this->sync($registration);

            return self::view(self::stateOf($registration->id)) ?? ['situacao' => 'fora', 'texto' => i::__('Fora do ar')];
        } finally {
            $app->conn->executeQuery("SELECT pg_advisory_unlock({$lock})", ['id' => $registration->id]);
        }
    }

    /**
     * @param ?array{situacao?: string, passo?: string} $state
     * @return ?array{situacao: string, texto: string} a situação para a tela, com o texto fixo; sem situação, null
     */
    static function view(?array $state): ?array
    {
        return match ($state['situacao'] ?? null) {
            'publicada' => ['situacao' => 'publicada', 'texto' => i::__('Publicada')],
            'falhou' => ['situacao' => 'falhou', 'texto' => self::stepText((string) ($state['passo'] ?? ''))],
            default => null,
        };
    }

    // O texto fixo de cada passo da publicação, para quem acompanha a falha.
    static function stepText(string $step): string
    {
        return match ($step) {
            'nome' => i::__('O nome do festejo está vazio ou longo demais.'),
            'evento' => i::__('O evento do festejo não foi gravado ou não ficou no ar.'),
            'agenda' => i::__('Os locais e os períodos da agenda não foram criados no evento.'),
            'arquivos' => i::__('Os arquivos do festejo não foram copiados para o evento.'),
            'links' => i::__('Os links e os vídeos do festejo não foram gravados no evento.'),
            'campos' => i::__('Os campos reabertos da inscrição não foram fechados.'),
            'aviso' => i::__('O aviso de aprovação não saiu.'),
            'saida' => i::__('O festejo não saiu do ar.'),
            default => i::__('Erro inesperado; veja o log do servidor.'),
        };
    }

    /** @return array<string, array> o metadado privado do evento */
    static function eventMetadata(): array
    {
        return [
            self::REGISTRATION => ['label' => i::__('Inscrição do festejo'), 'type' => 'integer', 'private' => true],
            self::LINKS => ['label' => i::__('Links e vídeos do festejo'), 'type' => 'json', 'private' => true],
        ];
    }

    // A chave do evento marcada na configuração do campo, sem conferência.
    static function markOf(RegistrationFieldConfiguration $field): mixed
    {
        return ((array) $field->config)[self::EVENT_KEY] ?? null;
    }

    // A chave está na lista do festejo e recebe o tipo do campo.
    static function acceptsEventKey(string $type, mixed $key): bool
    {
        return is_string($key) && in_array($type, self::EVENT_KEYS[$key] ?? [], true);
    }

    // O erro da marca do campo: chave ou tipo fora da lista, ou opção que o festejo não tem; sem marca, nenhum.
    static function markError(RegistrationFieldConfiguration $field): ?string
    {
        $key = self::markOf($field);

        if ($key === null) {
            return null;
        }

        if (!self::acceptsEventKey((string) $field->fieldType, $key)) {
            return i::__('A chave do evento não está na lista do festejo ou não aceita este tipo de campo');
        }

        $options = App::i()->getRegisteredMetadataByMetakey($key, Event::class)?->options ?: [];
        $values = array_map(fn ($option) => explode(':', (string) $option, 2)[0], (array) $field->fieldOptions);

        return $options && array_diff($values, array_map('strval', array_keys($options)))
            ? i::__('As opções do campo precisam ser as mesmas do festejo')
            : null;
    }

    // O evento foi montado pela aprovação de uma inscrição que aponta de volta para ele.
    static function isLinked(Event $event): bool
    {
        if (!$event->id) {
            return false;
        }

        $conn = App::i()->conn;
        $registration = (string) $conn->fetchOne('SELECT value FROM event_meta WHERE object_id = :id AND key = :key', ['id' => $event->id, 'key' => self::REGISTRATION]);

        return ctype_digit($registration) && (bool) $conn->fetchOne(
            'SELECT 1 FROM registration_meta WHERE object_id = :registration AND key = :key AND value = :event',
            ['registration' => (int) $registration, 'key' => self::EVENT, 'event' => (string) $event->id]
        );
    }

    /**
     * As inscrições dos eventos, pelo vínculo dos dois lados.
     *
     * @param int[] $eventIds
     * @return array<int, int> evento => inscrição
     */
    static function registrationsOf(array $eventIds): array
    {
        if (!$eventIds) {
            return [];
        }

        $rows = App::i()->conn->fetchAllKeyValue(
            'SELECT e.object_id, r.object_id FROM event_meta e
               JOIN registration_meta r ON r.object_id::text = e.value AND r.key = :event AND r.value = e.object_id::text
             WHERE e.key = :registration AND e.object_id IN (:ids)',
            ['event' => self::EVENT, 'registration' => self::REGISTRATION, 'ids' => array_map('intval', $eventIds)],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );

        return array_map('intval', $rows);
    }

    static function registrationOf(Event $event): ?int
    {
        return $event->id ? self::registrationsOf([$event->id])[$event->id] ?? null : null;
    }

    // O evento ligado a uma inscrição que está aprovada.
    static function isApproved(Event $event): bool
    {
        return self::isLinked($event) && (int) App::i()->conn->fetchOne(
            'SELECT r.status FROM registration r JOIN event_meta m ON m.value = r.id::text WHERE m.object_id = :id AND m.key = :key',
            ['id' => $event->id, 'key' => self::REGISTRATION]
        ) === Registration::STATUS_APPROVED;
    }

    /**
     * O festejo só passa a publicado ligado à inscrição aprovada, por qualquer caminho e mesmo com o controle de acesso
     * desligado: sem ela, fica na situação gravada.
     */
    static function keepOffTheAirWithoutRegistration(Event $event): void
    {
        if ((int) $event->status !== Event::STATUS_ENABLED || self::isApproved($event)) {
            return;
        }

        $stored = $event->id ? (int) App::i()->conn->fetchOne('SELECT status FROM event WHERE id = :id', ['id' => $event->id]) : Event::STATUS_DRAFT;

        if ($stored !== Event::STATUS_ENABLED) {
            $event->status = $stored;
        }
    }

    /**
     * Aprovada, publica o evento, fecha os campos reabertos se a versão é nova e avisa a cada aprovação (`$approving`);
     * sem ela, só o aviso pendente. Fora de aprovada, rascunho; com `$removing`, lixeira. A situação guarda o resultado.
     */
    function sync(Registration $registration, bool $removing = false, bool $approving = false): void
    {
        $app = App::i();
        $id = $registration->id;
        $lock = "hashtext('mdc.festivityPublication'), :id";
        $app->conn->executeQuery("SELECT pg_advisory_lock({$lock})", ['id' => $id]);
        $app->disableAccessControl();

        try {
            $before = self::stateOf($id);

            if ($removing || $registration->status !== Registration::STATUS_APPROVED) {
                $leaving = $removing
                    ? $this->attempt(fn () => $this->trash($registration), 'o festejo da inscrição %d não foi para a lixeira', $id, 'saida')
                    : $this->attempt(fn () => $this->unpublish($registration), 'o festejo da inscrição %d não saiu do ar', $id, 'saida');
                $state = $leaving === null ? null : ['situacao' => 'falhou', 'passo' => $leaving];
                $this->settle($registration, $before, $state, link: !$removing);
            } else {
                $notified = !$approving && (bool) ($before['avisado'] ?? $this->stored($id)['version'] !== null);
                $event = null;
                $failed = $this->attempt(fn () => $this->closeEditing($registration, $before), 'os campos reabertos da inscrição %d não foram fechados', $id, 'campos');
                $writing = $this->attempt(function () use ($registration, $before, &$event) {
                    $event = $this->write($registration, $before);
                }, 'o festejo da inscrição %d não foi publicado', $id, 'inesperado');
                $failed = $writing ?? $failed;

                if ($event && !$notified) {
                    $notice = $this->attempt(
                        fn () => (new Moderation)->notifyApproved($registration, (new FestivitySeal)->relationOf($event)?->singleUrl),
                        'o aviso de aprovação do festejo da inscrição %d não saiu', $id, 'aviso'
                    );
                    $notified = $notice === null;
                    $failed ??= $notice;
                }

                $state = $failed === null ? ['situacao' => 'publicada'] : ['situacao' => 'falhou', 'passo' => $failed];
                $this->settle($registration, $before, $state + ['avisado' => $notified]);
            }
        } finally {
            ApprovedUpdate::forget($id);
            $app->enableAccessControl();
            $this->attempt(fn () => $app->conn->executeQuery("SELECT pg_advisory_unlock({$lock})", ['id' => $id]), 'a trava da inscrição %d fica até o fim da conexão', $id);
        }
    }

    // Roda `$step`; o erro vai ao log com a mensagem e o id da inscrição. Devolve o passo que falhou; sem falha, null.
    private function attempt(callable $step, string $message, int $id, ?string $name = null): ?string
    {
        try {
            $step();

            return null;
        } catch (\Throwable $error) {
            App::i()->log->error(sprintf("MDC: {$message}: %s", $id, $error->getMessage()));

            return $error instanceof FestivityPublicationFailure ? $error->step : $name;
        }
    }

    /**
     * Roda um passo da escrita; o erro sai com o nome do passo.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function within(string $step, callable $write): mixed
    {
        try {
            return $write();
        } catch (FestivityPublicationFailure $failure) {
            throw $failure;
        } catch (\Throwable $error) {
            throw new FestivityPublicationFailure($step, $error->getMessage(), $error);
        }
    }

    /**
     * Grava a situação nova, ou tira a situação com `null`; a falha nova, de outro passo ou sem aviso, avisa a gestão.
     *
     * @param ?array{situacao?: string, passo?: string, avisado?: bool, gestao?: bool} $before
     * @param ?array{situacao?: string, passo?: string, avisado?: bool} $state
     */
    private function settle(Registration $registration, ?array $before, ?array $state, bool $link = true): void
    {
        $id = $registration->id;
        $failed = ($state['situacao'] ?? null) === 'falhou';
        $known = ($before['situacao'] ?? null) === 'falhou' && ($before['passo'] ?? null) === ($state['passo'] ?? null) && ($before['gestao'] ?? false);

        if ($failed) {
            $state['gestao'] = $known || $this->attempt(fn () => $this->warnManagement($registration, (string) $state['passo'], $link), 'a gestão não foi avisada da falha da inscrição %d', $id) === null;
        }

        $this->attempt(function () use ($id, $state) {
            if ($state === null) {
                App::i()->conn->executeStatement('DELETE FROM registration_meta WHERE object_id = :id AND key = :key', ['id' => $id, 'key' => self::STATE]);
            } else {
                $this->storeMeta($id, self::STATE, json_encode($state + ['em' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
        }, 'a situação da publicação da inscrição %d não foi gravada', $id);
    }

    // Avisa no sino os administradores do subsite do programa que a publicação do festejo falhou no passo dado.
    private function warnManagement(Registration $registration, string $step, bool $link): void
    {
        $users = App::i()->conn->fetchFirstColumn(
            "SELECT DISTINCT usr_id FROM role WHERE name IN ('admin', 'superAdmin') AND subsite_id IS NOT DISTINCT FROM :subsite",
            ['subsite' => (new FestivityOpportunity)->subsiteId()]
        );
        $number = htmlspecialchars((string) $registration->number, ENT_QUOTES);
        $message = sprintf(
            i::__('A publicação do festejo da inscrição %s falhou: %s'),
            $link ? sprintf('<a href="%s">%s</a>', htmlspecialchars((string) $registration->singleUrl, ENT_QUOTES), $number) : $number,
            htmlspecialchars(self::stepText($step), ENT_QUOTES)
        );

        foreach ($users as $user) {
            $notification = new Notification;
            $notification->user = App::i()->repo('User')->find((int) $user);
            $notification->message = $message;
            $notification->save(true);
        }
    }

    /**
     * Escreve o evento pela versão aprovada; devolve o evento no ar.
     *
     * @param ?array{situacao?: string, passo?: string} $state a situação lida no início da publicação
     */
    private function write(Registration $registration, ?array $state): ?Event
    {
        $stored = $this->stored($registration->id);
        $previous = $stored['version'];
        $evaluatedAt = ApprovedVersion::evaluatedAt($registration->id);
        $isNew = ApprovedVersion::isNew($previous, $evaluatedAt);
        $event = $stored['event'] ? $this->linkedEvent($stored['event'], $registration) : null;

        $written = ($state['situacao'] ?? 'publicada') === 'publicada' || in_array($state['passo'] ?? null, ['campos', 'aviso'], true);

        if (!$isNew && $event?->status === Event::STATUS_ENABLED && $written) {
            return $event;
        }

        $version = $isNew ? $this->version($registration, $evaluatedAt) + ['updatedAt' => ApprovedVersion::updatedAt($previous, $evaluatedAt)] : $previous;
        $fields = array_intersect_key((array) ($version['fields'] ?? []), self::EVENT_KEYS + self::copiedKeys());
        $name = (string) ($fields['name'] ?? '');

        if ($name === '' || mb_strlen($name) > self::NAME_LIMIT) {
            throw new FestivityPublicationFailure('nome', sprintf('o nome está vazio ou passa de %d caracteres', self::NAME_LIMIT));
        }

        $event = $this->within('evento', function () use ($event, $registration, $name, $fields) {
            $event ??= $this->createEvent($registration, $name);
            $this->writeEvent($event, $fields);

            return $event;
        });

        if ($event->status !== Event::STATUS_ENABLED) {
            throw new FestivityPublicationFailure('evento', 'o evento ficou fora do ar na aprovação');
        }

        $this->within('agenda', fn () => (new FestivityAgenda)->publish($registration, $event, (array) ($version['answers'] ?? [])));
        $this->within('arquivos', fn () => (new FestivityFiles)->publish($registration, $event, (array) ($version['files'] ?? []), $version['photos'] ?? null));
        $this->within('links', fn () => $this->publishLinks($registration, $event, (array) ($version['answers'] ?? [])));

        if ($isNew) {
            ApprovedVersion::store($registration->id, ApprovedVersion::FESTIVITY, $version);
        }

        return $event;
    }

    /**
     * @param int[] $ids
     * @return array<int, int> inscrição => festejo publicado ligado a ela
     */
    static function publishedEventsOf(array $ids): array
    {
        $conn = App::i()->conn;
        $links = $ids ? $conn->fetchAllKeyValue(
            'SELECT object_id, value FROM registration_meta WHERE key = :event AND object_id IN (:ids)',
            ['event' => self::EVENT, 'ids' => $ids],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        ) : [];
        $links = array_map('intval', array_filter($links, fn ($event) => ctype_digit((string) $event)));

        if (!$links) {
            return [];
        }

        // O evento publicado que aponta de volta para a mesma inscrição.
        $back = $conn->fetchAllKeyValue(
            'SELECT e.id, m.value FROM event e JOIN event_meta m ON m.object_id = e.id AND m.key = :registration
             WHERE e.id IN (:events) AND e.status = :enabled',
            ['registration' => self::REGISTRATION, 'events' => array_values($links), 'enabled' => Event::STATUS_ENABLED],
            ['events' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );

        return array_filter($links, fn ($event, $registration) => ($back[$event] ?? null) === (string) $registration, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Recalcula, pela árvore atual, o que o festejo publicado copiou da resposta aprovada nessa árvore (classificação
     * ou economia); grava o evento e a versão aprovada juntos, só quando muda, e devolve quantos. Com `$nodes`, só os
     * que marcaram algum desses itens. Em lotes de REFRESH_CHUNK, uma transação por lote.
     */
    function refreshCopies(string $tree, ?array $nodes = null): int
    {
        $app = App::i();
        $copier = self::COPIED_FIELD_TYPES[CurationTrees::of($tree)['field']];
        $sql = 'SELECT object_id FROM registration_meta WHERE key = :version';
        $params = ['version' => ApprovedVersion::FESTIVITY];

        if ($nodes !== null) {
            $nodes = array_unique(array_map('intval', $nodes));

            if (!$nodes) {
                return 0;
            }

            // O item aparece como `"id":N` no espelho da resposta guardada na versão aprovada.
            $sql .= ' AND value ~ :items';
            $params['items'] = '"id":(' . implode('|', $nodes) . ')[,}]';
        }

        $published = self::publishedEventsOf(array_map('intval', $app->conn->fetchFirstColumn($sql . ' ORDER BY object_id', $params)));
        $fields = array_flip($app->conn->fetchFirstColumn("SELECT 'field_' || id FROM registration_field_configuration WHERE field_type = ?", [CurationTrees::of($tree)['field']]));
        [$current, $equivalent] = $app->repo(Node::class)->findCurrent($tree);
        $changed = 0;

        $app->disableAccessControl();

        try {
            foreach (array_chunk($published, self::REFRESH_CHUNK, true) as $index => $chunk) {
                if ($index > 0) {
                    $app->em->clear();
                }

                $app->conn->beginTransaction();

                try {
                    foreach ($chunk as $registrationId => $eventId) {
                        $changed += (int) $this->refreshCopiesOf($registrationId, $eventId, $copier, $fields, $current, $equivalent);
                    }

                    $app->conn->commit();
                } catch (\Throwable $e) {
                    $app->conn->rollBack();

                    throw $e;
                }
            }
        } finally {
            $app->enableAccessControl();
        }

        return $changed;
    }

    /** Grava no evento e na versão aprovada as chaves recalculadas, se mudaram. */
    private function refreshCopiesOf(int $registrationId, int $eventId, string $copier, array $fields, array $tree, array $equivalent): bool
    {
        $app = App::i();
        $app->conn->executeQuery("SELECT pg_advisory_xact_lock(hashtext('mdc.festivityPublication'), :id)", ['id' => $registrationId]);
        $version = (array) ApprovedVersion::read($registrationId, ApprovedVersion::FESTIVITY);
        $copied = [];

        foreach (array_intersect_key((array) ($version['answers'] ?? []), $fields) as $answer) {
            if (is_array($answer)) {
                $copied = $copier::eventFields(TreeMirror::onCurrentTree($answer, $tree, $equivalent)) + $copied;
            }
        }

        $stored = (array) ($version['fields'] ?? []);

        if (!array_filter($copied, fn ($value, $key) => ($stored[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH)) {
            return false;
        }

        $event = $app->repo('Event')->find($eventId);

        foreach ($copied as $key => $value) {
            $event->$key = $value;
        }

        $event->save(true);
        $version['fields'] = array_replace($stored, $copied);
        ApprovedVersion::store($registrationId, ApprovedVersion::FESTIVITY, $version);

        return true;
    }

    // O evento publicado da inscrição, ligado a ela dos dois lados.
    static function publishedEventOf(Registration $registration): ?Event
    {
        $id = self::publishedEventsOf([$registration->id])[$registration->id] ?? null;

        return $id ? App::i()->repo('Event')->find($id) : null;
    }

    private function unpublish(Registration $registration): void
    {
        $event = $this->linkedEventOf($registration);

        if ($event?->status === Event::STATUS_ENABLED) {
            $event->status = Event::STATUS_DRAFT;
            $event->save(true);
        }

        if ($event) {
            (new FestivityFiles)->hide($event);
        }
    }

    // O evento vai para a lixeira sem o selo.
    private function trash(Registration $registration): void
    {
        $event = $this->linkedEventOf($registration);

        if ($event) {
            (new FestivitySeal)->remove($event);
            $event->delete(true);
        }
    }

    private function linkedEventOf(Registration $registration): ?Event
    {
        $id = $this->stored($registration->id)['event'];

        return $id ? $this->linkedEvent($id, $registration) : null;
    }

    /** @return array{event: ?int, version: ?array} o vínculo e a versão gravados, lidos do banco */
    private function stored(int $registrationId): array
    {
        $event = App::i()->conn->fetchOne(
            'SELECT value FROM registration_meta WHERE object_id = :id AND key = :event',
            ['id' => $registrationId, 'event' => self::EVENT]
        );

        return ['event' => (int) $event ?: null, 'version' => ApprovedVersion::read($registrationId, ApprovedVersion::FESTIVITY)];
    }

    // O evento do dono da inscrição, fora da lixeira, que aponta de volta para ela.
    private function linkedEvent(int $eventId, Registration $registration): ?Event
    {
        $linked = App::i()->conn->fetchOne(
            'SELECT 1 FROM event e JOIN event_meta m ON m.object_id = e.id AND m.key = :key AND m.value = :registration
             WHERE e.id = :event AND e.agent_id = :owner AND e.status >= :draft',
            ['key' => self::REGISTRATION, 'registration' => (string) $registration->id, 'event' => $eventId, 'owner' => $registration->owner->id, 'draft' => Event::STATUS_DRAFT]
        );

        return $linked ? App::i()->repo('Event')->find($eventId) : null;
    }

    /**
     * O que foi ao evento, pela chave de cada campo; as respostas visíveis, menos as que gravam em outra entidade; e
     * o anexo de cada grupo.
     *
     * @return array<string, mixed> evaluatedAt, fields (chave => valor), answers (campo => resposta), files (grupo)
     */
    private function version(Registration $registration, ?string $evaluatedAt): array
    {
        $opportunity = $registration->opportunity;
        $fields = [];

        foreach ($opportunity->registrationFieldConfigurations as $field) {
            $visible = $registration->isFieldVisisble($field);
            $key = $this->eventKeyOf($field);
            $copier = self::COPIED_FIELD_TYPES[$field->fieldType] ?? null;

            if ($copier && $visible) {
                $fields = $copier::eventFields($registration->{$field->fieldName}) + $fields;
            } elseif ($copier) {
                $fields += $copier::clearedEventFields();
            }

            if ($key === FestivityFields::CONSENT && $visible) {
                $checked = filter_var($registration->{$field->fieldName}, FILTER_VALIDATE_BOOLEAN);
                $fields[$key] = $checked ? (string) $registration->sentTimestamp?->format('Y-m-d H:i:s') : '';
            } elseif ($key && $visible) {
                $fields[$key] = trim((string) $registration->{$field->fieldName});
            } elseif ($key) {
                $fields[$key] ??= '';
            }
        }

        return ['evaluatedAt' => $evaluatedAt, 'fields' => $fields, 'photos' => $this->photosOf($registration)] + ApprovedVersion::answersAndFiles($registration);
    }

    /** @return list<array{id: int, name: string}> as fotos dos campos de fotos que a inscrição exibe */
    private function photosOf(Registration $registration): array
    {
        $photos = [];

        foreach (FestivityPhotosField::fieldsOf($registration) as $field) {
            foreach (FestivityPhotosField::photos((array) $registration->{$field->fieldName}, $registration) as $file) {
                $photos[] = ['id' => $file->id, 'name' => $file->name];
            }
        }

        return $photos;
    }

    // O vídeo e os links da versão, só os endereços da web, vão ao evento; os que a publicação criou e saíram, saem.
    private function publishLinks(Registration $registration, Event $event, array $answers): void
    {
        $items = [];

        foreach (FestivityFields::videoFields($registration->opportunity) as $field) {
            foreach (FestivityVideoField::of($answers[$field->fieldName] ?? null) as $video) {
                $items[] = ['title' => $video['title'] ?: i::__('Vídeo do festejo'), 'value' => $video['value']];
            }
        }

        foreach ($registration->opportunity->registrationFieldConfigurations as $field) {
            if ($field->fieldType === 'links') {
                array_push($items, ...array_values((array) ($answers[$field->fieldName] ?? [])));
            }
        }

        $items = array_values(array_filter($items, fn ($item) => AgentLinks::isWebAddress(trim((string) (((array) $item)['value'] ?? '')))));
        $conn = App::i()->conn;
        $created = (array) json_decode((string) $conn->fetchOne(
            'SELECT value FROM event_meta WHERE object_id = :id AND key = :key',
            ['id' => $event->id, 'key' => self::LINKS]
        ), true);

        AgentLinks::sync($event, $items, $created, fn (array $mine) => $conn->executeStatement(
            "INSERT INTO event_meta (id, object_id, key, value) VALUES (nextval('event_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $event->id, 'key' => self::LINKS, 'value' => json_encode((object) $mine, JSON_UNESCAPED_UNICODE)]
        ));
    }

    /** @return array<string, true> as chaves do evento que os tipos de campo próprios preenchem */
    private static function copiedKeys(): array
    {
        $keys = array_map(fn ($type) => $type::COPIED_EVENT_KEYS, array_values(self::COPIED_FIELD_TYPES));

        return array_fill_keys(array_merge(...$keys), true);
    }

    // A chave do evento do campo, quando a marca é aceita; a recusada vai ao log.
    private function eventKeyOf(RegistrationFieldConfiguration $field): ?string
    {
        $key = self::markOf($field);

        if ($key === null || self::acceptsEventKey((string) $field->fieldType, $key)) {
            return $key;
        }

        App::i()->log->error(sprintf('MDC: o campo %s tem destino recusado no evento: %s.', $field->fieldName, json_encode($key)));

        return null;
    }

    // Insere o rascunho, fixa o subsite do programa e grava o vínculo dos dois lados.
    private function createEvent(Registration $registration, string $name): Event
    {
        $event = new Event;
        $event->owner = $registration->owner;
        $event->name = $name;
        $event->status = Event::STATUS_DRAFT;
        $event->save(true);

        $event->setSubsite($registration->opportunity->subsite);
        $event->{self::REGISTRATION} = $registration->id;
        $event->save(true);

        $this->storeMeta($registration->id, self::EVENT, (string) $event->id);

        return $event;
    }

    /** @param array<string, string> $fields */
    private function writeEvent(Event $event, array $fields): void
    {
        foreach ($fields as $key => $value) {
            $event->$key = $value;
        }

        $event->status = Event::STATUS_ENABLED;
        $event->save(true);
    }

    private function storeMeta(int $registrationId, string $key, string $value): void
    {
        App::i()->conn->executeStatement(
            "INSERT INTO registration_meta (id, object_id, key, value) VALUES (nextval('registration_meta_id_seq'), :id, :key, :value)
             ON CONFLICT (object_id, key) DO UPDATE SET value = EXCLUDED.value",
            ['id' => $registrationId, 'key' => $key, 'value' => $value]
        );
    }

    // Com versão nova, fecha os campos reabertos para o dono, no banco e na inscrição carregada.
    private function closeEditing(Registration $registration, ?array $state): void
    {
        $isNew = ApprovedVersion::isNew($this->stored($registration->id)['version'], ApprovedVersion::evaluatedAt($registration->id));

        if ($isNew || ($state['passo'] ?? null) === 'campos') {
            ApprovedVersion::closeEditing($registration);
        }
    }
}
