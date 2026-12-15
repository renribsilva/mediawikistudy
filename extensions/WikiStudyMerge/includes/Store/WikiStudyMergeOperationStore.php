<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\WikiStudyMerge\Store;

use MediaWiki\Logging\DatabaseLogEntry;
use Wikimedia\Rdbms\IDatabase;

final class WikiStudyMergeOperationStore {

    private const TABLE = 'wikistudymerge_operation';

    public const STATUS_MERGING = 'merging';
    public const STATUS_MERGED = 'merged';
    public const STATUS_DELETING = 'deleting';
    public const STATUS_COMPLETED = 'completed';

    private IDatabase $db;

    public function __construct( IDatabase $db ) {
        $this->db = $db;
    }

    /**
     * Cria uma operação ou recupera a já existente.
     *
     * O campo "created" indica se esta chamada inseriu o registro.
     * Uma operação existente não deve ser executada automaticamente.
     */
    public function createOrGet(
        int $sourceUserId,
        string $sourceUsername,
        int $targetUserId,
        string $targetUsername
    ): array {
        if (
            $sourceUserId <= 0 ||
            $targetUserId <= 0 ||
            $sourceUserId === $targetUserId
        ) {
            throw new \InvalidArgumentException(
                'Invalid source or target user ID.'
            );
        }

        if (
            $sourceUsername === '' ||
            $targetUsername === '' ||
            $sourceUsername === $targetUsername
        ) {
            throw new \InvalidArgumentException(
                'Invalid source or target username.'
            );
        }

        $this->db->insert(
            self::TABLE,
            [
                'wsm_source_user_id' => $sourceUserId,
                'wsm_source_username' => $sourceUsername,
                'wsm_target_user_id' => $targetUserId,
                'wsm_target_username' => $targetUsername,
                'wsm_status' => self::STATUS_MERGING,
                'wsm_failed_pages' => null,
                'wsm_created_at' => wfTimestampNow( TS_MW ),
                'wsm_updated_at' => wfTimestampNow( TS_MW ),
            ],
            __METHOD__,
            [ 'IGNORE' ]
        );

        $created = $this->db->affectedRows() === 1;

        $operation = $this->findByPair(
            $sourceUserId,
            $targetUserId
        );

        if ( $operation === null ) {
            throw new \RuntimeException(
                'Could not create or retrieve merge operation.'
            );
        }

        if (
            $operation['wsm_source_username'] !== $sourceUsername ||
            $operation['wsm_target_username'] !== $targetUsername
        ) {
            throw new \RuntimeException(
                'Merge operation identity mismatch.'
            );
        }

        return [
            'created' => $created,
            'operation' => $operation,
        ];
    }

    /**
     * Recupera uma operação pelo par de usuários.
     */
    public function findByPair(
        int $sourceUserId,
        int $targetUserId
    ): ?array {
        $row = $this->db->selectRow(
            self::TABLE,
            '*',
            [
                'wsm_source_user_id' => $sourceUserId,
                'wsm_target_user_id' => $targetUserId,
            ],
            __METHOD__
        );

        if ( !$row ) {
            return null;
        }

        return $this->normalizeRow( (array)$row );
    }

    /**
    * Recupera uma operação pelo nome original da origem e pelo ID do destino.
    *
    * Permite localizar a operação mesmo depois da exclusão da conta de origem.
    * Como o mesmo nome pode ter sido usado por contas diferentes ao longo do
    * tempo, devolve a operação mais recente.
    */
    public function findBySourceUsername(
        string $sourceUsername,
        int $targetUserId
    ): ?array {
        $row = $this->db->selectRow(
            self::TABLE,
            '*',
            [
                'wsm_source_username' => $sourceUsername,
                'wsm_target_user_id' => $targetUserId,
            ],
            __METHOD__,
            [ 'ORDER BY' => 'wsm_id DESC' ]
        );

        if ( !$row ) {
            return null;
        }

        return $this->normalizeRow( (array)$row );
    }

    /**
     * Atualiza o estado somente se ele ainda for o esperado.
     */
    public function updateStatus(
        int $operationId,
        string $expectedStatus,
        string $newStatus,
        ?array $failedPages = null
    ): bool {
        $allowedStatuses = [
            self::STATUS_MERGING,
            self::STATUS_MERGED,
            self::STATUS_DELETING,
            self::STATUS_COMPLETED,
        ];

        if (
            $operationId <= 0 ||
            !in_array( $expectedStatus, $allowedStatuses, true ) ||
            !in_array( $newStatus, $allowedStatuses, true )
        ) {
            throw new \InvalidArgumentException(
                'Invalid operation ID or status.'
            );
        }

        $fields = [
            'wsm_status' => $newStatus,
            'wsm_updated_at' => wfTimestampNow( TS_MW ),
        ];

        if ( $failedPages !== null ) {
            $fields['wsm_failed_pages'] = json_encode(
                $failedPages,
                JSON_THROW_ON_ERROR |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            );
        }

        $this->db->update(
            self::TABLE,
            $fields,
            [
                'wsm_id' => $operationId,
                'wsm_status' => $expectedStatus,
            ],
            __METHOD__
        );

        return $this->db->affectedRows() === 1;
    }

    /**
     * Verifica se o UserMerge registrou a mesclagem deste par.
     */
    public function hasMergeLog(
        int $sourceUserId,
        string $sourceUsername,
        int $targetUserId,
        string $targetUsername
    ): bool {
        $rows = $this->db->select(
            'logging',
            [ 'log_type', 'log_action', 'log_params' ],
            [
                'log_type' => 'usermerge',
                'log_action' => 'mergeuser',
                'log_namespace' => NS_USER,
                'log_title' => $targetUsername,
            ],
            __METHOD__
        );

        foreach ( $rows as $row ) {
            $entry = DatabaseLogEntry::newFromRow( $row );
            $params = $entry->getParameters();

            if (
                (int)( $params['oldId'] ?? 0 ) === $sourceUserId &&
                (int)( $params['newId'] ?? 0 ) === $targetUserId &&
                ( $params['oldName'] ?? null ) === $sourceUsername &&
                ( $params['newName'] ?? null ) === $targetUsername
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verifica se o UserMerge registrou a exclusão da conta de origem.
     */
    public function hasDeleteLog(
        int $sourceUserId,
        string $sourceUsername
    ): bool {
        $rows = $this->db->select(
            'logging',
            [ 'log_type', 'log_action', 'log_params' ],
            [
                'log_type' => 'usermerge',
                'log_action' => 'deleteuser',
                'log_namespace' => NS_USER,
                'log_title' => $sourceUsername,
            ],
            __METHOD__
        );

        foreach ( $rows as $row ) {
            $entry = DatabaseLogEntry::newFromRow( $row );
            $params = $entry->getParameters();

            if (
                (int)( $params['oldId'] ?? 0 ) === $sourceUserId &&
                ( $params['oldName'] ?? null ) === $sourceUsername
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Converte o registro do banco para um array utilizável.
     */
    private function normalizeRow( array $row ): array {
        $failedPages = $row['wsm_failed_pages'];

        if ( $failedPages === null || $failedPages === '' ) {
            $row['wsm_failed_pages'] = [];
            return $row;
        }

        $decoded = json_decode(
            $failedPages,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if ( !is_array( $decoded ) ) {
            throw new \RuntimeException(
                'Invalid failed pages data in merge operation.'
            );
        }

        $row['wsm_failed_pages'] = $decoded;

        return $row;
    }
}
