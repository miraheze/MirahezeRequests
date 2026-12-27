<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Specials\Pager;

use MediaWiki\Context\IContextSource;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\User\UserFactory;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;

class RequestLocalPermissionsQueuePager extends RequestQueuePager {

	public function __construct(
		IContextSource $context,
		MirahezeRequestsDatabaseService $dbService,
		LinkRenderer $linkRenderer,
		UserFactory $userFactory,
		string $requester,
		string $status,
		string $type,
		private readonly string $wiki,
		private readonly string $username,
	) {
		parent::__construct( $context, $dbService, $linkRenderer, $userFactory, $requester, $status, $type );
	}

	/** @inheritDoc */
	protected function getFieldNames(): array {
		$fields = [
			'request_timestamp' => $this->msg( 'mirahezerequests-label-requested-date' )->text(),
			'request_wiki' => $this->msg( 'requestlocalpermissions-wiki' )->text(),
			'request_username' => $this->msg( 'requestlocalpermissions-username' )->text(),
			'request_permissions' => $this->msg( 'requestlocalpermissions-permissions' )->text(),
			'request_actor' => $this->msg( 'mirahezerequests-label-requester' )->text(),
		];

		if ( $this->type === 'closed' ) {
			$fields['request_completed_timestamp'] = $this->msg( 'mirahezerequests-label-completed-date' )->text();
			$fields['request_completed_actor'] = $this->msg( 'mirahezerequests-label-donetby' )->text();
		}

		$fields['request_status'] = $this->msg( 'mirahezerequests-label-status' )->text();

		return $fields;
	}

	/** @inheritDoc */
	protected function formatRowValue( string $name, $value ): string {
		return match ( $name ) {
			'request_timestamp', 'request_completed_timestamp' => htmlspecialchars(
				$this->getLanguage()->userTimeAndDate( $value, $this->getUser() )
			),
			'request_wiki', 'request_username' => htmlspecialchars( $value ),
			'request_permissions' => htmlspecialchars( $this->getLanguage()->commaList(
				array_map( $this->getLanguage()->getGroupName( ... ), explode( ',', $value ) )
			) ),
			'request_actor', 'request_completed_actor' => htmlspecialchars(
				$this->userFactory->newFromActorId( (int)$value )->getName()
			),
			default => "Unable to format $name",
		};
	}

	/** @inheritDoc */
	protected function formatStatusLabel( string $status ): string {
		return $this->msg( "mirahezerequests-status-$status" )->text();
	}

	/** @inheritDoc */
	protected function getTableName(): string {
		return 'localpermissions_requests';
	}

	/** @inheritDoc */
	protected function getRequestFields(): array {
		$fields = [
			'request_actor',
			'request_id',
			'request_status',
			'request_timestamp',
			'request_wiki',
			'request_username',
			'request_permissions',
		];

		if ( $this->type === 'closed' ) {
			$fields[] = 'request_completed_timestamp';
			$fields[] = 'request_completed_actor';
		}

		return $fields;
	}

	/** @inheritDoc */
	protected function getExtraConds(): array {
		$conds = [];

		if ( $this->wiki !== '' ) {
			$conds['request_wiki'] = $this->wiki;
		}

		if ( $this->username !== '' ) {
			$conds['request_username'] = $this->username;
		}

		return $conds;
	}

	/** @inheritDoc */
	protected function getStatusPageName(): string {
		return 'RequestLocalPermissionsQueue';
	}
}
