<?php

namespace MediaWiki\Extension\WikiStudyMerge\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\UserMerge\MergeUser;
use MediaWiki\Extension\UserMerge\UserMergeLogger;
use MediaWiki\Extension\WikiStudyMerge\Store\WikiStudyMergeOperationStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\ParamValidator\TypeDef\UserDef;
use Wikimedia\ParamValidator\ParamValidator;

class ApiWikiStudyMerge extends ApiBase {

    private static function getInstitutionalUsername(): string {
        $username = getenv( 'MEDIAWIKI_INSTITUTIONAL_USERNAME' );

        if ( $username === false || trim( $username ) === '' ) {
          throw new \RuntimeException(
              'MEDIAWIKI_INSTITUTIONAL_USERNAME não está configurada.'
          ); 
        }

        return trim( $username );
    }

    private const BUREAUCRAT_USERNAME = 'WikiBureau';

    public function execute() {
        $this->checkUserRightsAny( 'usermerge' );

        $params = $this->extractRequestParams();

        $sourceIdentity = $params['from'];
        $targetIdentity = $params['to'];

        $sourceUsername = $sourceIdentity->getName();

        // Impede a conta institucional e a conta burocrata como origem.
        if (
            $sourceUsername === self::getInstitutionalUsername() ||
            $sourceUsername === self::BUREAUCRAT_USERNAME
        ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidsource'
            );
        }

        // O destino precisa existir.
        if ( !$targetIdentity->isRegistered() ) {
            $this->dieWithError(
                'wikistudymerge-invalid-target',
                'invalidtarget'
            );
        }

        $services = MediaWikiServices::getInstance();

        $targetUser = $services->getUserFactory()
            ->newFromUserIdentity( $targetIdentity );

        // Garante que o destino seja a conta institucional.
        if ( $targetUser->getName() !== self::getInstitutionalUsername() ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'to' ],
                'invalidtarget'
            );
        }

        $targetUserId = $targetUser->getId();

        // Utiliza a conexão primária para evitar leituras atrasadas.
        $db = $services->getDBLoadBalancer()
            ->getConnection( DB_PRIMARY );

        $store = new WikiStudyMergeOperationStore( $db );

        $sourceRegistered = $sourceIdentity->isRegistered();
        $created = false;

        // O nome de usuário é derivado do ID do usuário do WikiStudy, então a
        // mesma pessoa pode ter várias contas MediaWiki com o mesmo nome em
        // momentos diferentes (cria, exclui, cria de novo). O que as distingue
        // é o ID da conta na MediaWiki, que nunca é reutilizado.
        if ( $sourceRegistered ) {
            // Origem existente: procura a operação desta conta específica.
            $operation = $store->findByPair(
                $sourceIdentity->getId(),
                $targetUserId
            );
        } else {
            // Origem já excluída: recupera a operação mais recente com esse
            // nome, para concluir uma exclusão interrompida.
            $operation = $store->findBySourceUsername(
                $sourceUsername,
                $targetUserId
            );
        }

        if ( $operation !== null ) {
            // Uma conta recriada com o mesmo nome não pode assumir
            // automaticamente a operação de uma conta anterior.
           if (
                (
                    $sourceRegistered &&
                    (int)$operation['wsm_source_user_id'] !==
                        $sourceIdentity->getId()
                ) ||
                $operation['wsm_source_username'] !== $sourceUsername ||
                $operation['wsm_target_username'] !==
                    $targetUser->getName()
            ) {
                $this->dieOperationUncertain();
            } 
        } elseif ( $sourceRegistered ) {
            // Não existe operação anterior: registra uma nova.
            $sourceUser = $services->getUserFactory()
                ->newFromUserIdentity( $sourceIdentity );

            if (
                $sourceUser->getId() === $this->getUser()->getId()
            ) {
                $this->dieWithError(
                    [ 'apierror-invalidparam', 'from' ],
                    'invalidsource'
                );
            }

            $result = $store->createOrGet(
                $sourceUser->getId(),
                $sourceUser->getName(),
                $targetUserId,
                $targetUser->getName()
            );

            $created = $result['created'];
            $operation = $result['operation'];
        } else {
            // Sem conta de origem e sem operação registrada,
            // não existe evidência suficiente para recuperar o fluxo.
            $this->dieWithError(
                'wikistudymerge-invalid-source',
                'invalidsource'
            );
        }

        $sourceUserId = (int)$operation['wsm_source_user_id'];

        // Também protege contra uma operação cuja origem seja o executor.
        if ( $sourceUserId === $this->getUser()->getId() ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidsource'
            );
        }

        // Verifica os registros oficiais do UserMerge.
        $hasMergeLog = $store->hasMergeLog(
            $sourceUserId,
            $sourceUsername,
            $targetUserId,
            $targetUser->getName()
        );

        $hasDeleteLog = $store->hasDeleteLog(
            $sourceUserId,
            $sourceUsername
        );

        $status = $operation['wsm_status'];

        // Um registro de exclusão sem o respectivo registro de merge
        // representa uma inconsistência que precisa de inspeção.
        if ( $hasDeleteLog && !$hasMergeLog ) {
            $this->dieOperationUncertain();
        }

        /*
         * Recuperação de uma operação cuja origem já não existe.
         */
        if ( !$sourceRegistered ) {
            if ( !$hasMergeLog ) {
                $this->dieOperationUncertain();
            }

            if ( $hasDeleteLog ) {
              /*
              * Os logs oficiais comprovam que a mesclagem e a exclusão
              * foram concluídas.
              *
              * Limitação: se a exclusão terminar, mas a persistência do
              * estado completed falhar, a lista failed_pages poderá ser
              * perdida. O UserMerge não registra essa lista no log de
              * exclusão, portanto não é possível recuperá-la nesta etapa.
              *
              * A operação é marcada como concluída sem repetir a exclusão,
              * preservando a segurança dos dados.
              */ 
              $this->markCompleted( $store, $operation );

                $this->respondSuccess(
                    $sourceUsername,
                    $targetUser->getName(),
                    true,
                    $operation['wsm_failed_pages']
                );

                return;
            }

            // Sem log de exclusão, não podemos afirmar que a exclusão
            // aconteceu nem tentar executá-la novamente.
            if (
                $params['delete'] ||
                $status === WikiStudyMergeOperationStore::STATUS_DELETING ||
                $status === WikiStudyMergeOperationStore::STATUS_COMPLETED
            ) {
                $this->dieOperationUncertain();
            }

            // A mesclagem foi comprovada, mas a origem não existe.
            // Como não foi solicitada exclusão, recuperamos o merge.
            if (
                $status === WikiStudyMergeOperationStore::STATUS_MERGING
            ) {
                $this->transitionStatus(
                    $store,
                    $operation,
                    WikiStudyMergeOperationStore::STATUS_MERGED
                );
            } elseif (
                $status !== WikiStudyMergeOperationStore::STATUS_MERGED
            ) {
                $this->dieOperationUncertain();
            }

            $this->respondSuccess(
                $sourceUsername,
                $targetUser->getName(),
                false,
                []
            );

            return;
        }

        /*
         * A origem ainda existe.
         */
        $sourceUser = $services->getUserFactory()
            ->newFromUserIdentity( $sourceIdentity );

        // Uma conta existente junto com um log de exclusão ou estado
        // completed indica inconsistência.
        if (
            $hasDeleteLog ||
            $status === WikiStudyMergeOperationStore::STATUS_COMPLETED
        ) {
            $this->dieOperationUncertain();
        }

        $mergeUser = null;

        if ( $hasMergeLog ) {
            // A mesclagem já aconteceu. Apenas recupera o estado.
            if (
                $status === WikiStudyMergeOperationStore::STATUS_MERGING
            ) {
                $this->transitionStatus(
                    $store,
                    $operation,
                    WikiStudyMergeOperationStore::STATUS_MERGED
                );
            } elseif (
                $status !== WikiStudyMergeOperationStore::STATUS_MERGED
            ) {
                // Especialmente importante: não repetir uma exclusão
                // interrompida no estado deleting.
                $this->dieOperationUncertain();
            }
        } else {
            // Só a chamada que criou a operação pode iniciar o merge.
            // Uma operação anterior sem log não é repetida automaticamente.
            if (
                !$created ||
                $status !== WikiStudyMergeOperationStore::STATUS_MERGING
            ) {
                $this->dieOperationUncertain();
            }

            $mergeUser = new MergeUser(
                $sourceUser,
                $targetUser,
                new UserMergeLogger(),
                $services->getDatabaseBlockStore()
            );

            $mergeUser->merge( $this->getUser(), __METHOD__ );

            // Confirma a conclusão por meio do log oficial.
            if (
                !$store->hasMergeLog(
                    $sourceUserId,
                    $sourceUsername,
                    $targetUserId,
                    $targetUser->getName()
                )
            ) {
                $this->dieOperationUncertain();
            }

            $this->transitionStatus(
                $store,
                $operation,
                WikiStudyMergeOperationStore::STATUS_MERGED
            );
        }

        // Se a exclusão não foi solicitada, encerra após o merge.
        if ( !$params['delete'] ) {
            $this->respondSuccess(
                $sourceUsername,
                $targetUser->getName(),
                false,
                []
            );

            return;
        }

        /*
         * Exclusão da origem.
         *
         * Só entramos aqui a partir do estado merged.
         * Uma operação que já estava em deleting não é repetida.
         */
        if (
            $operation['wsm_status'] !==
            WikiStudyMergeOperationStore::STATUS_MERGED
        ) {
            $this->dieOperationUncertain();
        }

        $this->transitionStatus(
            $store,
            $operation,
            WikiStudyMergeOperationStore::STATUS_DELETING
        );

        if ( $mergeUser === null ) {
            $mergeUser = new MergeUser(
                $sourceUser,
                $targetUser,
                new UserMergeLogger(),
                $services->getDatabaseBlockStore()
            );
        }

        $failedMoves = $mergeUser->delete(
            $this->getUser(),
            static fn ( ...$args ) => wfMessage( ...$args )
        );

        $failedPages = [];

        foreach ( $failedMoves as $oldTitle => $newTitle ) {
            $failedPages[] = [
                'from' => $oldTitle,
                'to' => $newTitle->getPrefixedText(),
            ];
        }

        // A exclusão só é considerada concluída com o log oficial.
        if (
            !$store->hasDeleteLog(
                $sourceUserId,
                $sourceUsername
            )
        ) {
            $this->dieOperationUncertain();
        }

        $this->transitionStatus(
            $store,
            $operation,
            WikiStudyMergeOperationStore::STATUS_COMPLETED,
            $failedPages
        );

        $this->respondSuccess(
            $sourceUsername,
            $targetUser->getName(),
            true,
            $failedPages
        );
    }

    /**
     * Realiza uma transição condicional de estado.
     */
    private function transitionStatus(
        WikiStudyMergeOperationStore $store,
        array &$operation,
        string $newStatus,
        ?array $failedPages = null
    ): void {
        $currentStatus = $operation['wsm_status'];

        if (
            !$store->updateStatus(
                (int)$operation['wsm_id'],
                $currentStatus,
                $newStatus,
                $failedPages
            )
        ) {
            $this->dieOperationUncertain();
        }

        $operation['wsm_status'] = $newStatus;

        if ( $failedPages !== null ) {
            $operation['wsm_failed_pages'] = $failedPages;
        }
    }

    /**
     * Reconcilia uma operação cuja mesclagem e exclusão
     * já foram comprovadas pelos logs oficiais.
     */
    private function markCompleted(
        WikiStudyMergeOperationStore $store,
        array &$operation
    ): void {
        $status = $operation['wsm_status'];

        if ( $status === WikiStudyMergeOperationStore::STATUS_COMPLETED ) {
            return;
        }

        if ( $status === WikiStudyMergeOperationStore::STATUS_MERGING ) {
            $this->transitionStatus(
                $store,
                $operation,
                WikiStudyMergeOperationStore::STATUS_MERGED
            );
        }

        if (
            $operation['wsm_status'] ===
            WikiStudyMergeOperationStore::STATUS_MERGED
        ) {
            $this->transitionStatus(
                $store,
                $operation,
                WikiStudyMergeOperationStore::STATUS_DELETING
            );
        }

        if (
            $operation['wsm_status'] ===
            WikiStudyMergeOperationStore::STATUS_DELETING
        ) {
            $this->transitionStatus(
                $store,
                $operation,
                WikiStudyMergeOperationStore::STATUS_COMPLETED
            );
        }

        if (
            $operation['wsm_status'] !==
            WikiStudyMergeOperationStore::STATUS_COMPLETED
        ) {
            $this->dieOperationUncertain();
        }
    }

    /**
     * Retorna o resultado da operação.
     */
    private function respondSuccess(
        string $sourceUsername,
        string $targetUsername,
        bool $deleted,
        array $failedPages
    ): void {
        $this->getResult()->addValue(
            null,
            'wikistudymerge',
            [
                'status' => $deleted ? 'deleted' : 'merged',
                'from' => $sourceUsername,
                'to' => $targetUsername,
                'delete' => $deleted,
                'failed_pages' => $failedPages,
            ]
        );
    }

    /**
     * Interrompe uma operação cuja situação não pode ser comprovada.
     */
    private function dieOperationUncertain(): void {
        $this->dieWithError(
            'wikistudymerge-operation-uncertain',
            'operationuncertain'
        );
    }

    public function getAllowedParams() {
        return [
            'from' => [
                ParamValidator::PARAM_TYPE => 'user',
                ParamValidator::PARAM_REQUIRED => true,
                UserDef::PARAM_ALLOWED_USER_TYPES => [ 'name' ],
                UserDef::PARAM_RETURN_OBJECT => true,
            ],
            'to' => [
                ParamValidator::PARAM_TYPE => 'user',
                ParamValidator::PARAM_REQUIRED => true,
                UserDef::PARAM_ALLOWED_USER_TYPES => [ 'name' ],
                UserDef::PARAM_RETURN_OBJECT => true,
            ],
            'delete' => [
                ParamValidator::PARAM_TYPE => 'boolean',
                ParamValidator::PARAM_DEFAULT => false,
            ],
        ];
    }

    public function needsToken() {
        return 'csrf';
    }

    public function isWriteMode() {
        return true;
    }
}
