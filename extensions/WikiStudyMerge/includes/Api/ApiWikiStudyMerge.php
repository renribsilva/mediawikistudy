<?php

namespace MediaWiki\Extension\WikiStudyMerge\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\MediaWikiServices;
use Wikimedia\ParamValidator\ParamValidator;

class ApiWikiStudyMerge extends ApiBase {

    public function execute() {
        $this->checkUserRightsAny( 'usermerge' );

        $params = $this->extractRequestParams();

        $userFactory = MediaWikiServices::getInstance()->getUserFactory();

        $sourceUser = $userFactory->newFromName( $params['from'] );
        $targetUser = $userFactory->newFromName( $params['to'] );

        // Verifica se as contas existem.
        if (
            !$sourceUser ||
            $sourceUser->idForName() === 0
        ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidparam'
            );
        }

        if (
            !$targetUser ||
            $targetUser->idForName() === 0
        ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'to' ],
                'invalidparam'
            );
        }

        // Impede que origem e destino sejam a mesma conta.
        if ( $sourceUser->getId() === $targetUser->getId() ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from/to' ],
                'invalidparam'
            );
        }

        // Impede que o executor seja a origem do merge.
        if ( $sourceUser->getId() === $this->getUser()->getId() ) {
            $this->dieWithError(
                [ 'apierror-invalidparam', 'from' ],
                'invalidparam'
            );
        }

        $this->getResult()->addValue(
            null,
            'wikistudymerge',
            [
                'status' => 'validated',
                'from' => $sourceUser->getName(),
                'to' => $targetUser->getName(),
                'delete' => $params['delete']
            ]
        );
    }

    public function getAllowedParams() {
        return [
            'from' => [
                ParamValidator::PARAM_TYPE => 'user',
                ParamValidator::PARAM_REQUIRED => true
            ],
            'to' => [
                ParamValidator::PARAM_TYPE => 'user',
                ParamValidator::PARAM_REQUIRED => true
            ],
            'delete' => [
                ParamValidator::PARAM_TYPE => 'boolean',
                ParamValidator::PARAM_DFLT => false
            ]
        ];
    }

    public function isWriteMode() {
        return false;
    }
}
