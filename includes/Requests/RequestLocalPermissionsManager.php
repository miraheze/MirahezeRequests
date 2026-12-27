<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Requests;

use MediaWiki\Config\Config;
use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Wikimedia\Rdbms\SelectQueryBuilder;

class RequestLocalPermissionsManager extends RequestManager {

	private const string TABLE = 'localpermissions_requests';

	private const string COMMENTS_TABLE = 'localpermissions_request_comments';

	public function __construct(
		private readonly MirahezeRequestsDatabaseService $dbService,
		private readonly UserFactory $userFactory,
		private readonly ActorNormalization $actorNormalization,
		private readonly Config $config,
		private readonly ExtensionRegistry $extensionRegistry,
	) {
		parent::__construct(
			'localpermissions',
			$this->dbService,
			$this->userFactory,
		);
	}

	/**
	 * @param array $row Columns from the form, including the timestamp
	 * @param UserIdentity $requester The account it was submitted from
	 * @return int The request ID
	 */
	public function create( array $row, UserIdentity $requester ): int {
		$dbw = $this->dbService->getDbw();

		$dbw->newInsertQueryBuilder()
			->insertInto( self::TABLE )
			->row( [
				'request_actor' => $this->actorNormalization->acquireActorId( $requester, $dbw ),
				'request_status' => MirahezeRequestsStatus::Pending->value,
			] + $row )
			->caller( __METHOD__ )
			->execute();

		$id = $dbw->insertId();
		$this->getById( $id );

		return $id;
	}

	public function hasOpenRequest( string $wiki, string $username, string $permissions, string $action ): bool {
		return (bool)$this->dbService->getDbw()->newSelectQueryBuilder()
			->select( 'request_id' )
			->from( self::TABLE )
			->where( [
				'request_wiki' => $wiki,
				'request_username' => $username,
				'request_permissions' => $permissions,
				'request_action' => $action,
				'request_status' => MirahezeRequestsStatus::OPEN,
			] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * Atomic, so two handlers can't act on one request.
	 *
	 * @return bool False if the loaded request is no longer pending
	 */
	public function resolve( string $status, UserIdentity $performer ): bool {
		$dbw = $this->dbService->getDbw();

		$dbw->newUpdateQueryBuilder()
			->update( self::TABLE )
			->set( [
				'request_status' => $status,
				'request_completed_timestamp' => $dbw->timestamp(),
				'request_completed_actor' => $this->actorNormalization->acquireActorId( $performer, $dbw ),
			] )
			->where( [
				'request_id' => $this->getId(),
				'request_status' => MirahezeRequestsStatus::Pending->value,
			] )
			->caller( __METHOD__ )
			->execute();

		return (bool)$dbw->affectedRows();
	}

	public function reopen(): void {
		$this->dbService->getDbw()->newUpdateQueryBuilder()
			->update( self::TABLE )
			->set( [
				'request_status' => MirahezeRequestsStatus::Pending->value,
				'request_completed_timestamp' => null,
				'request_completed_actor' => null,
			] )
			->where( [ 'request_id' => $this->getId() ] )
			->caller( __METHOD__ )
			->execute();
	}

	public function addComment( string $comment, UserIdentity $user ): void {
		$dbw = $this->dbService->getDbw();

		$dbw->newInsertQueryBuilder()
			->insertInto( self::COMMENTS_TABLE )
			->row( [
				'request_id' => $this->getId(),
				'request_comment_actor' => $this->actorNormalization->acquireActorId( $user, $dbw ),
				'request_comment_timestamp' => $dbw->timestamp(),
				'request_comment_text' => $comment,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @return array<int,array{id:int,comment:string,timestamp:string,user:User}>
	 */
	public function getComments(): array {
		$res = $this->dbService->getDbw()->newSelectQueryBuilder()
			->select( [
				'request_comment_id',
				'request_comment_actor',
				'request_comment_timestamp',
				'request_comment_text',
			] )
			->from( self::COMMENTS_TABLE )
			->where( [ 'request_id' => $this->getId() ] )
			->orderBy( 'request_comment_timestamp', SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchResultSet();

		$comments = [];
		foreach ( $res as $row ) {
			$comments[] = [
				'id' => (int)$row->request_comment_id,
				'comment' => $row->request_comment_text,
				'timestamp' => $row->request_comment_timestamp,
				'user' => $this->userFactory->newFromActorId( (int)$row->request_comment_actor ),
			];
		}

		return $comments;
	}

	public function sendNotification( string $comment, string $type, User $user ): void {
		if ( !$this->extensionRegistry->isLoaded( 'Echo' ) ) {
			return;
		}

		$receivers = [ $this->getRequester() ];
		foreach ( $this->getComments() as $commentInfo ) {
			$receivers[] = $commentInfo['user'];
		}

		$notified = [];
		foreach ( $receivers as $receiver ) {
			if ( !$receiver->equals( $user ) && !isset( $notified[$receiver->getName()] ) ) {
				$notified[$receiver->getName()] = true;

				Event::create( [
					'type' => $type,
					'extra' => [
						'request-id' => $this->getId(),
						'request-url' => $this->getRequestUrl(),
						'comment' => $comment,
						'notifyAgent' => true,
					],
					'agent' => $receiver,
				] );
			}
		}
	}

	public function sendNewRequestNotification(): void {
		if ( !$this->extensionRegistry->isLoaded( 'Echo' ) ) {
			return;
		}

		foreach ( $this->config->get( ConfigNames::LocalPermissionsUsersNotifiedOnAllRequests ) as $userName ) {
			$receiver = $this->userFactory->newFromName( $userName );
			if ( !$receiver || !$receiver->isAllowed( 'handle-requestlocalpermissions' ) ) {
				continue;
			}

			Event::create( [
				'type' => 'requestlocalpermissions-new-request',
				'extra' => [
					'request-id' => $this->getId(),
					'request-url' => $this->getRequestUrl(),
					'reason' => $this->getReason(),
					'requester' => $this->getRequester()->getName(),
					'wiki' => $this->getWiki(),
					'notifyAgent' => true,
				],
				'agent' => $receiver,
			] );
		}
	}

	public function getRequestUrl(): string {
		return SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$this->getId() )->getFullURL();
	}

	public function getRequester(): User {
		return $this->userFactory->newFromActorId( (int)$this->row->request_actor );
	}

	public function getCompletedUser(): ?User {
		if ( $this->row->request_completed_actor === null ) {
			return null;
		}

		return $this->userFactory->newFromActorId( (int)$this->row->request_completed_actor );
	}

	public function getCompletedTimestamp(): ?string {
		return $this->row->request_completed_timestamp;
	}

	public function getWiki(): string {
		return $this->row->request_wiki;
	}

	public function getUsername(): string {
		return $this->row->request_username;
	}

	public function getAction(): string {
		return $this->row->request_action;
	}

	/**
	 * @return non-empty-list<string>
	 */
	public function getPermissions(): array {
		return explode( ',', $this->row->request_permissions );
	}

	public function getLink(): ?string {
		return $this->row->request_link;
	}

	public function getReason(): string {
		return $this->row->request_reason;
	}
}
