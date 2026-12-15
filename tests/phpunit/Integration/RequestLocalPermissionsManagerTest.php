<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Tests\Integration;

use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Requests\RequestLocalPermissionsManager;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group Database
 * @covers \Miraheze\MirahezeRequests\Requests\RequestLocalPermissionsManager
 */
class RequestLocalPermissionsManagerTest extends MediaWikiIntegrationTestCase {

	private function getManager(): RequestLocalPermissionsManager {
		// Fresh instance: row state lives on the object, not the service.
		$this->resetServices();
		return $this->getServiceContainer()->get( 'RequestLocalPermissionsManager' );
	}

	private function newRow( array $overrides = [] ): array {
		return array_merge( [
			'request_timestamp' => $this->getDb()->timestamp(),
			'request_wiki' => WikiMap::getCurrentWikiId(),
			'request_username' => 'MirahezeRequestsTestUser',
			'request_action' => 'grant',
			'request_permissions' => 'sysop,bureaucrat',
			'request_link' => null,
			'request_reason' => 'Test',
		], $overrides );
	}

	private function createRequest( array $overrides = [] ): RequestLocalPermissionsManager {
		$manager = $this->getManager();
		$manager->create( $this->newRow( $overrides ), $this->getMutableTestUser()->getUser() );
		return $manager;
	}

	public function testCreateLoadsThePendingRequest(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$manager = $this->getManager();
		$id = $manager->create(
			$this->newRow( [ 'request_link' => 'https://example.org/discussion' ] ),
			$requester
		);

		$this->assertSame( $id, $manager->getId() );
		$this->assertTrue( $manager->exists() );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $manager->getStatus() );
		$this->assertTrue( $requester->equals( $manager->getRequester() ) );
		$this->assertSame( WikiMap::getCurrentWikiId(), $manager->getWiki() );
		$this->assertSame( 'MirahezeRequestsTestUser', $manager->getUsername() );
		$this->assertSame( 'grant', $manager->getAction() );
		$this->assertSame( 'https://example.org/discussion', $manager->getLink() );
		$this->assertSame( 'Test', $manager->getReason() );
		$this->assertNull( $manager->getCompletedUser() );
		$this->assertNull( $manager->getCompletedTimestamp() );
	}

	public function testPermissionsAreStoredAsAList(): void {
		$manager = $this->createRequest( [ 'request_permissions' => 'sysop,bureaucrat,checkuser' ] );

		$this->assertSame( [ 'sysop', 'bureaucrat', 'checkuser' ], $manager->getPermissions() );
	}

	public function testLinkIsOptional(): void {
		$manager = $this->createRequest();

		$this->assertNull( $manager->getLink() );
	}

	public function testHasOpenRequestMatchesOnlyUnhandledIdenticalRequests(): void {
		$manager = $this->createRequest();
		$wiki = WikiMap::getCurrentWikiId();

		$user = 'MirahezeRequestsTestUser';

		$this->assertTrue( $manager->hasOpenRequest( $wiki, $user, 'sysop,bureaucrat', 'grant' ) );
		$this->assertFalse( $manager->hasOpenRequest( $wiki, $user, 'sysop', 'grant' ) );
		$this->assertFalse( $manager->hasOpenRequest( $wiki, $user, 'sysop,bureaucrat', 'remove' ) );
		$this->assertFalse( $manager->hasOpenRequest( 'otherwiki', $user, 'sysop,bureaucrat', 'grant' ) );

		$handler = $this->getTestSysop()->getUser();
		$this->assertTrue( $manager->resolve( MirahezeRequestsStatus::Declined->value, $handler ) );
		$this->assertFalse( $manager->hasOpenRequest( $wiki, $user, 'sysop,bureaucrat', 'grant' ) );
	}

	public function testResolveOnlyActsOnPendingRequests(): void {
		$manager = $this->createRequest();
		$handler = $this->getTestSysop()->getUser();

		$this->assertTrue( $manager->resolve( MirahezeRequestsStatus::Complete->value, $handler ) );
		$this->assertFalse(
			$manager->resolve( MirahezeRequestsStatus::Declined->value, $handler ),
			'A second handler must not be able to act on the same request'
		);

		$manager->getById( $manager->getId() );
		$this->assertSame( MirahezeRequestsStatus::Complete->value, $manager->getStatus() );
		$this->assertTrue( $handler->equals( $manager->getCompletedUser() ) );
		$this->assertNotNull( $manager->getCompletedTimestamp() );
	}

	public function testReopenUndoesResolve(): void {
		$manager = $this->createRequest();
		$manager->resolve( MirahezeRequestsStatus::Complete->value, $this->getTestSysop()->getUser() );

		$manager->reopen();

		$manager->getById( $manager->getId() );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $manager->getStatus() );
		$this->assertNull( $manager->getCompletedUser() );
		$this->assertNull( $manager->getCompletedTimestamp() );
	}

	public function testCommentsAreListedNewestFirst(): void {
		$manager = $this->createRequest();
		$first = $this->getTestUser()->getUser();
		$second = $this->getTestSysop()->getUser();

		try {
			ConvertibleTimestamp::setFakeTime( '20261201000000' );
			$manager->addComment( 'First', $first );
			ConvertibleTimestamp::setFakeTime( '20261202000000' );
			$manager->addComment( 'Second', $second );
		} finally {
			ConvertibleTimestamp::setFakeTime( false );
		}

		$comments = $manager->getComments();
		$this->assertCount( 2, $comments );
		$this->assertSame( 'Second', $comments[0]['comment'] );
		$this->assertTrue( $second->equals( $comments[0]['user'] ) );
		$this->assertSame( 'First', $comments[1]['comment'] );
		$this->assertTrue( $first->equals( $comments[1]['user'] ) );
	}

	public function testCommentsBelongToTheirRequest(): void {
		$manager = $this->createRequest();
		$manager->addComment( 'Mine', $this->getTestUser()->getUser() );

		$other = $this->createRequest();
		$this->assertSame( [], $other->getComments() );
	}

	public function testRequestUrlPointsToTheQueue(): void {
		$manager = $this->createRequest();

		$this->assertStringContainsString(
			'RequestLocalPermissionsQueue/' . $manager->getId(),
			$manager->getRequestUrl()
		);
	}

	public function testNotificationsCanBeSentWhetherOrNotEchoIsLoaded(): void {
		$this->overrideConfigValue( 'MirahezeRequestsLocalPermissionsUsersNotifiedOnAllRequests', [ 'Anyone' ] );
		$manager = $this->createRequest();

		$manager->sendNewRequestNotification();
		$manager->sendNotification(
			'Hello',
			'requestlocalpermissions-request-comment',
			$this->getTestSysop()->getUser()
		);
		$this->addToAssertionCount( 1 );
	}
}
