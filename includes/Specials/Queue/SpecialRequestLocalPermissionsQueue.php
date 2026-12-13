<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Specials\Queue;

use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupAssignmentService;
use MediaWiki\User\UserGroupManagerFactory;
use Miraheze\MirahezeRequests\Requests\RequestLocalPermissionsManager;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\MirahezeRequests\Specials\Pager\RequestLocalPermissionsQueuePager;
use Miraheze\MirahezeRequests\Specials\Viewer\RequestLocalPermissionsViewer;
use Miraheze\MirahezeRequests\Specials\Viewer\RequestViewer;

class SpecialRequestLocalPermissionsQueue extends RequestQueue {

	public function __construct(
		MirahezeRequestsDatabaseService $dbService,
		UserFactory $userFactory,
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly UserGroupAssignmentService $userGroupAssignmentService,
		private readonly RequestLocalPermissionsManager $requestManager,
	) {
		parent::__construct(
			'RequestLocalPermissionsQueue',
			'handle-requestlocalpermissions',
			$dbService,
			$userFactory
		);
	}

	/** @inheritDoc */
	protected function makeViewer(): RequestViewer {
		return new RequestLocalPermissionsViewer(
			$this->getContext(),
			$this->actorStoreFactory,
			$this->userGroupManagerFactory,
			$this->userGroupAssignmentService,
			$this->requestManager,
		);
	}

	/** @inheritDoc */
	protected function showFilterAndPager(): void {
		$request = $this->getRequest();
		if ( $request->wasPosted() ) {
			$this->getOutput()->redirect( $this->getPageTitle()->getFullURL( $request->getValues(
				'type', 'wiki', 'username', 'requester', 'sort', 'asc', 'desc', 'offset', 'dir', 'limit', 'uselang'
			) ) );
			return;
		}

		parent::showFilterAndPager();
	}

	/** @inheritDoc */
	protected function getFiltersFromRequest(): array {
		$req = $this->getRequest();

		return parent::getFiltersFromRequest() + [
			'wiki' => $req->getText( 'wiki' ),
			'username' => $req->getText( 'username' ),
		];
	}

	/** @inheritDoc */
	protected function buildFilterFormDescriptor( array $filters ): array {
		return [
			'wiki' => [
				'type' => 'text',
				'name' => 'wiki',
				'label-message' => 'requestlocalpermissions-wiki',
				'default' => $filters['wiki'],
			],
			'username' => [
				'type' => 'text',
				'name' => 'username',
				'label-message' => 'requestlocalpermissions-username',
				'default' => $filters['username'],
			],
			'requester' => [
				'type' => 'user',
				'name' => 'requester',
				'label-message' => 'mirahezerequests-label-requester',
				'exist' => true,
				'default' => $filters['requester'],
			],
		];
	}

	/** @inheritDoc */
	protected function buildPager( array $filters, string $type ): RequestLocalPermissionsQueuePager {
		return new RequestLocalPermissionsQueuePager(
			$this->getContext(),
			$this->dbService,
			$this->getLinkRenderer(),
			$this->userFactory,
			$filters['requester'],
			$filters['status'],
			$type,
			$filters['wiki'],
			$filters['username']
		);
	}
}
