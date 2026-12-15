<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Specials;

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\Html\Html;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\UserGroupManagerFactory;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\FieldValidator;
use Miraheze\MirahezeRequests\Requests\RequestLocalPermissionsManager;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;

class SpecialRequestLocalPermissions extends SpecialRequest {

	private const int MAX_LINK_LENGTH = 1024;

	private int $requestId = 0;

	public function __construct(
		MirahezeRequestsDatabaseService $dbService,
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly RequestLocalPermissionsManager $requestManager,
	) {
		parent::__construct( 'LocalPermissions', 'request-localpermissions', $dbService );
	}

	/**
	 * @inheritDoc
	 * @throws ErrorPageError
	 */
	public function execute( $par ): void {
		$this->requireLogin( 'requestlocalpermissions-notloggedin' );
		// Html::successBox uses Codex classes.
		$this->getOutput()->addModuleStyles( 'mediawiki.codex.messagebox.styles' );

		parent::execute( $par );
	}

	/**
	 * @inheritDoc
	 * @throws UserBlockedError
	 */
	public function checkPermissions(): void {
		parent::checkPermissions();

		$block = $this->getUser()->getBlock();
		if ( $block && $block->appliesToRight( 'request-localpermissions' ) ) {
			throw new UserBlockedError( $block );
		}
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		$permissions = [];
		foreach ( $this->getConfig()->get( ConfigNames::LocalPermissions ) as $permission ) {
			$permissions["group-$permission"] = $permission;
		}

		return [
			'wiki' => [
				'type' => 'text',
				'label-message' => 'requestlocalpermissions-wiki',
				'help-message' => 'requestlocalpermissions-wiki-help',
				'required' => true,
				'validation-callback' => $this->isValidDatabase( ... ),
				'maxlength' => 64,
			],
			'for' => [
				'type' => 'radio',
				'label-message' => 'requestlocalpermissions-for',
				'options-messages' => [
					'requestlocalpermissions-for-self' => 'self',
					'requestlocalpermissions-for-other' => 'other',
				],
				'default' => 'self',
				'required' => true,
			],
			'username' => [
				'type' => 'user',
				'label-message' => 'requestlocalpermissions-username',
				'hide-if' => [ '!==', 'for', 'other' ],
				'required' => true,
				'excludetemp' => true,
			],
			'action' => [
				'type' => 'radio',
				'label-message' => 'requestlocalpermissions-action',
				'options-messages' => [
					'requestlocalpermissions-action-grant' => 'grant',
					'requestlocalpermissions-action-remove' => 'remove',
				],
				'default' => 'grant',
				'required' => true,
			],
			'permissions' => [
				'type' => 'multiselect',
				'label-message' => 'requestlocalpermissions-permissions',
				'options-messages' => $permissions,
				'required' => true,
			],
			'link' => [
				'type' => 'url',
				'label-message' => 'requestlocalpermissions-link',
				'help-message' => 'requestlocalpermissions-link-help',
				'validation-callback' => $this->isValidLink( ... ),
				'maxlength' => self::MAX_LINK_LENGTH,
			],
			'reason' => [
				'type' => 'textarea',
				'rows' => 4,
				'label-message' => 'requestlocalpermissions-reason',
				'required' => true,
				'maxlength' => FieldValidator::MAX_TEXT_LENGTH,
				'validation-callback' => fn ( ?string $reason ) => FieldValidator::validateLength(
					$reason, FieldValidator::MAX_TEXT_LENGTH, $this
				),
			],
		];
	}

	private function isValidDatabase( ?string $wiki ): Message|true {
		if (
			!in_array( $wiki, $this->getConfig()->get( MainConfigNames::LocalDatabases ), true ) ||
			$wiki === WikiMap::getCurrentWikiId()
		) {
			return $this->msg( 'requestlocalpermissions-invalid-wiki' );
		}

		return true;
	}

	private function isValidLink( ?string $link ): Message|true {
		if ( $link === null || $link === '' ) {
			return true;
		}

		if ( !preg_match( '#^https?://#i', $link ) || !filter_var( $link, FILTER_VALIDATE_URL ) ) {
			return $this->msg( 'requestlocalpermissions-invalid-link' );
		}

		return FieldValidator::validateLength( $link, self::MAX_LINK_LENGTH, $this );
	}

	/** @inheritDoc */
	protected function getInsertRow( array $data, string $timestamp ): array {
		return [
			'request_timestamp' => $timestamp,
			'request_wiki' => $data['wiki'],
			'request_username' => $data['username'],
			'request_action' => $data['action'],
			'request_permissions' => implode( ',', $data['permissions'] ),
			'request_link' => $data['link'] ?: null,
			'request_reason' => $data['reason'],
		];
	}

	/** @inheritDoc */
	public function onSubmit( array $data ): Status {
		$username = $data['for'] === 'other' ? $data['username'] : $this->getUser()->getName();
		$target = $this->actorStoreFactory->getUserIdentityLookup( $data['wiki'] )
			->getUserIdentityByName( $username );

		if ( !$target ) {
			return Status::newFatal( 'requestlocalpermissions-error-nouser', $username, $data['wiki'] );
		}

		$data['username'] = $target->getName();

		$grant = $data['action'] === 'grant';
		$current = $this->userGroupManagerFactory->getUserGroupManager( $data['wiki'] )->getUserGroups( $target );
		$invalid = $grant ?
			array_intersect( $data['permissions'], $current ) :
			array_diff( $data['permissions'], $current );
		if ( $invalid ) {
			return Status::newFatal(
				$grant ? 'requestlocalpermissions-error-hasgroups' : 'requestlocalpermissions-error-lacksgroups',
				$data['username'],
				$this->getLanguage()->commaList( array_map( $this->getLanguage()->getGroupName( ... ), $invalid ) ),
				count( $invalid )
			);
		}

		if ( $this->requestManager->hasOpenRequest(
			$data['wiki'], $data['username'], implode( ',', $data['permissions'] ), $data['action']
		) ) {
			return Status::newFatal( 'requestlocalpermissions-error-duplicate' );
		}

		$this->requestId = $this->requestManager->create(
			$this->getInsertRow( $data, $this->dbService->getDbw()->timestamp() ),
			$this->getUser()
		);

		$logEntry = new ManualLogEntry( 'requestlocalpermissions', 'request' );
		$logEntry->setPerformer( $this->getUser() );
		$logEntry->setTarget( SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$this->requestId ) );
		$logEntry->setComment( $data['reason'] );
		$logEntry->setParameters( [
			'4:request-link:requestID' => $this->requestId,
			'5::requestTarget' => $data['username'] . '@' . $data['wiki'],
			'6::permissions' => implode( ', ', $data['permissions'] ),
		] );
		$logEntry->publish( $logEntry->insert() );

		$this->requestManager->sendNewRequestNotification();

		return Status::newGood();
	}

	/** @inheritDoc */
	public function onSuccess(): void {
		$requestId = (string)$this->requestId;
		$requestLink = $this->getLinkRenderer()->makeLink(
			SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', $requestId ),
			$requestId
		);
		$this->getOutput()->addHTML( Html::successBox(
			$this->msg( 'mirahezerequests-success' )->rawParams( $requestLink )->parse()
		) );
	}
}
