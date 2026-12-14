<?php

namespace MediaWiki\Extension\WikiStudyMerge\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\UserMerge\MergeUser;
use MediaWiki\Extension\UserMerge\UserMergeLogger;
use MediaWiki\MediaWikiServices;
use MediaWiki\ParamValidator\TypeDef\UserDef;
use Wikimedia\ParamValidator\ParamValidator;

class ApiWikiStudyMerge extends ApiBase {

    public function execute() {
        $this->checkUserRightsAny( 'usermerge' );

        $params = $this->extractRequestParams();

        $sourceIdentity = $params['from'];
        $targetIdentity = $params['to'];

        // Verifica se a origem existe.
        if ( !$sourceIdentity->isRegistered() ) {
            $this->dieWithError(
                'wikistudymerge-invalid-source',
                'invalidsource'
            );
        }

        // Verifica se o destino existe.
        if ( !$targetIdentity->isRegistered() ) {
            $this->dieWithError(
                'wikistudymerge-invalid-target',
                'invalidtarget'
            );
        }

        $userFactory = MediaWikiServices::getInstance()->getUserFactory();

        $sourceUser = $userFactory->newFromUserIdentity( $sourceIdentity );
        $targetUser = $userFactory->newFromUserIdentity( $targetIdentity );

        // Impede que a conta institucional seja utilizada como origem.
        if ( $sourceUser->getName() === 'WS01a26b63-4f24-7f00-9114-c5e4e2adb4ae' ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidsource'
            );
        }

        // Impede que a conta burocrata seja utilizada como origem.
        if ( $sourceUser->getName() === 'WikiBureau' ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidsource'
            );
        }

        // Garante que a conta institucional seja o destino.
        if ( $targetUser->getName() !== 'WS01a26b63-4f24-7f00-9114-c5e4e2adb4ae' ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'to' ],
                'invalidtarget'
            );
        }

        // Impede origem e destino iguais.
        if ( $sourceUser->getId() === $targetUser->getId() ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from/to' ],
                'invalidparam'
            );
        }

        // Impede que o executor seja a origem.
        if ( $sourceUser->getId() === $this->getUser()->getId() ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidparam'
            );
        }

        $services = MediaWikiServices::getInstance();

        // Instancia o mecanismo oficial do UserMerge.
        $mergeUser = new MergeUser(
            $sourceUser,
            $targetUser,
            new UserMergeLogger(),
            $services->getDatabaseBlockStore()
        );

        // Executa a mesclagem das referências.
        $mergeUser->merge( $this->getUser(), __METHOD__ );

        $failedPages = [];

        // Exclui a origem somente quando solicitado.
        if ( $params['delete'] ) {
            $failedMoves = $mergeUser->delete(
                $this->getUser(),
                static fn ( ...$args ) => wfMessage( ...$args )
            );

            foreach ( $failedMoves as $oldTitle => $newTitle ) {
                $failedPages[] = [
                    'from' => $oldTitle,
                    'to' => $newTitle->getPrefixedText()
                ];
            }
        }

        $this->getResult()->addValue(
            null,
            'wikistudymerge',
            [
                'status' => $params['delete'] ? 'deleted' : 'merged',
                'from' => $sourceUser->getName(),
                'to' => $targetUser->getName(),
                'delete' => $params['delete'],
                'failed_pages' => $failedPages
            ]
        );
    }

    public function getAllowedParams() {
        return [
            'from' => [
                ParamValidator::PARAM_TYPE => 'user',
                ParamValidator::PARAM_REQUIRED => true,
                UserDef::PARAM_ALLOWED_USER_TYPES => [ 'name' ],
                UserDef::PARAM_RETURN_OBJECT => true
            ],
            'to' => [
                ParamValidator::PARAM_TYPE => 'user',
                ParamValidator::PARAM_REQUIRED => true,
                UserDef::PARAM_ALLOWED_USER_TYPES => [ 'name' ],
                UserDef::PARAM_RETURN_OBJECT => true
            ],
            'delete' => [
                ParamValidator::PARAM_TYPE => 'boolean',
                ParamValidator::PARAM_DEFAULT => false
            ]
        ];
    }

    public function isWriteMode() {
        return true;
    }
}
