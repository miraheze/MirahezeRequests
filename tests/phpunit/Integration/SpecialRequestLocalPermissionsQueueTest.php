<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Tests\Integration;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Logging\DatabaseLogEntry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\UserGroupAssignmentService;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Requests\RequestLocalPermissionsManager;
use RuntimeException;
use SpecialPageTestBase;

/**
 * @group Database
 * @covers \Miraheze\MirahezeRequests\Specials\Queue\SpecialRequestLocalPermissionsQueue
 * @covers \Miraheze\MirahezeRequests\Specials\Viewer\RequestLocalPermissionsViewer
 * @covers \Miraheze\MirahezeRequests\Specials\Pager\RequestLocalPermissionsQueuePager
 */
class SpecialRequestLocalPermissionsQueueTest extends SpecialPageTestBase {

	protected function setUp(): void {
		parent::setUp();
		$this->setGroupPermissions( 'sysop', 'handle-requestlocalpermissions', true );
	}

	/** @inheritDoc */
	protected function newSpecialPage(): SpecialPage {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'RequestLocalPermissionsQueue' );
	}

	private function getManager(): RequestLocalPermissionsManager {
		return $this->getServiceContainer()->get( 'RequestLocalPermissionsManager' );
	}

	private function newRequest( UserIdentity $requester, array $overrides = [] ): int {
		return $this->getManager()->create( array_merge( [
			'request_timestamp' => $this->getDb()->timestamp(),
			'request_wiki' => WikiMap::getCurrentWikiId(),
			'request_username' => $this->getTestUser()->getUser()->getName(),
			'request_action' => 'grant',
			'request_permissions' => 'sysop,bureaucrat',
			'request_link' => null,
			'request_reason' => 'Test',
		], $overrides ), $requester );
	}

	/** @param string[] $groups */
	private function acceptPost( array $groups, array $extra = [] ): array {
		return [ 'wpsubmit-accept' => 1, 'wpsubmit-accept-groups' => $groups ] + $extra;
	}

	private function getLogText( string $action ): string {
		$row = $this->getDb()->newSelectQueryBuilder()
			->queryInfo( DatabaseLogEntry::getSelectQueryData() )
			->where( [ 'log_type' => 'requestlocalpermissions', 'log_action' => $action ] )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertNotFalse( $row );

		$formatter = $this->getServiceContainer()->getLogFormatterFactory()
			->newFromEntry( DatabaseLogEntry::newFromRow( $row ) );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setLanguage( 'qqx' );
		$formatter->setContext( $context );

		return $formatter->getActionText();
	}

	private function getRequestStatus( int $id ): string {
		$manager = $this->getManager();
		$manager->getById( $id );
		return $manager->getStatus();
	}

	/** @return string[] */
	private function getCommentTexts( int $id ): array {
		$manager = $this->getManager();
		$manager->getById( $id );
		return array_column( $manager->getComments(), 'comment' );
	}

	private function mockAssignmentService( array $changeable, ?callable $configure = null ): void {
		$service = $this->createMock( UserGroupAssignmentService::class );
		$service->method( 'getChangeableGroups' )->willReturn( $changeable + [ 'restricted' => [] ] );
		if ( $configure ) {
			$configure( $service );
		}
		$this->setService( 'UserGroupAssignmentService', $service );
	}

	/**
	 * @param string $par
	 * @param array $postData
	 * @return array{0:string,1:\MediaWiki\Request\WebResponse}
	 */
	private function executeAsHandler( string $par, array $postData ): array {
		return $this->executeSpecialPage(
			$par,
			new FauxRequest( $postData, (bool)$postData ),
			'qqx',
			$this->getTestSysop()->getAuthority()
		);
	}

	public function testRequiresHandleRight(): void {
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( '', null, 'qqx', $this->getTestUser()->getAuthority() );
	}

	public function testRequestPageIsForHandlersRequestersAndCommenters(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$id = $this->newRequest( $requester, [ 'request_reason' => 'Unique reason text' ] );

		[ $html ] = $this->executeSpecialPage(
			(string)$id, new FauxRequest(), 'qqx', $this->getTestUser()->getAuthority()
		);
		$this->assertStringContainsString( '(mirahezerequests-nopermission)', $html );
		$this->assertStringNotContainsString( 'Unique reason text', $html );

		[ $html ] = $this->executeSpecialPage( (string)$id, new FauxRequest(), 'qqx', $requester );
		$this->assertStringContainsString( 'Unique reason text', $html );
		$this->assertStringNotContainsString( 'submit-accept', $html, 'Read-only for the requester' );

		$this->setGroupPermissions( 'user', 'comment-requestlocalpermissions', true );
		[ $html ] = $this->executeSpecialPage(
			(string)$id, new FauxRequest(), 'qqx', $this->getTestUser()->getAuthority()
		);
		$this->assertStringContainsString( 'Unique reason text', $html );
		$this->assertStringContainsString( 'submit-comment', $html );
		$this->assertStringNotContainsString( 'submit-accept', $html, 'Commenters cannot handle' );
	}

	public function testLoggedOutUsersCannotViewRequests(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );

		[ $html ] = $this->executeSpecialPage( (string)$id, new FauxRequest(), 'qqx' );

		$this->assertStringContainsString( '(mirahezerequests-nopermission)', $html );
	}

	public function testUnknownRequestIsNotFound(): void {
		[ $html ] = $this->executeAsHandler( '999999', [] );

		$this->assertStringContainsString( '(mirahezerequests-notfound)', $html );
	}

	public function testDetailsShowEveryRequestedPermissionAndTheLink(): void {
		$id = $this->newRequest(
			$this->getMutableTestUser()->getUser(),
			[ 'request_link' => 'https://example.org/discussion' ]
		);

		[ $html ] = $this->executeAsHandler( (string)$id, [] );

		$this->assertStringContainsString( '(group-sysop)', $html );
		$this->assertStringContainsString( '(group-bureaucrat)', $html );
		$this->assertStringContainsString( 'href="https://example.org/discussion"', $html );
	}

	public function testHandlersSeeTheCurrentGroupsOfTheRequesterAndTheTargetUser(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$target = $this->getTestSysop()->getUser();
		$wiki = WikiMap::getCurrentWikiId();

		$id = $this->newRequest( $requester, [ 'request_username' => $requester->getName() ] );
		[ $html ] = $this->executeAsHandler( (string)$id, [] );
		$this->assertSame( 1, substr_count( $html, '<div class="cdx-message__content">' ) );
		$this->assertStringContainsString(
			'(requestlocalpermissions-info-groups: ' . $requester->getName() . ', ' . $wiki,
			$html
		);

		$id = $this->newRequest( $requester, [ 'request_username' => $target->getName() ] );
		[ $html ] = $this->executeAsHandler( (string)$id, [] );
		$this->assertSame( 2, substr_count( $html, '<div class="cdx-message__content">' ) );
		$this->assertStringContainsString(
			'(requestlocalpermissions-info-groups: ' . $target->getName() . ', ' . $wiki . ', ',
			$html
		);
		$this->assertStringContainsString( '(group-sysop)', $html );
	}

	public function testRequestersDoNotSeeTheGroupsNotice(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$id = $this->newRequest( $requester );

		[ $html ] = $this->executeSpecialPage( (string)$id, new FauxRequest(), 'qqx', $requester );

		$this->assertStringNotContainsString( '(requestlocalpermissions-info-groups', $html );
	}

	public function testHandlersAreNotAskedForAReason(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );

		[ $html ] = $this->executeAsHandler( (string)$id, [] );

		$this->assertStringNotContainsString( 'wpsubmit-accept-reason', $html );
	}

	/** @dataProvider provideLinks */
	public function testRightsLogReasonLinksToTheRequest( ?string $link, string $expected ): void {
		$id = $this->newRequest(
			$this->getMutableTestUser()->getUser(),
			[ 'request_permissions' => 'sysop', 'request_link' => $link ]
		);
		$requestLink = 'Per [[m:Special:RequestLocalPermissionsQueue/' . $id . '|Request]]';
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop' ], 'remove' => [] ],
			function ( $service ) use ( $requestLink, $expected ): void {
				$service->expects( $this->once() )->method( 'saveChangesToUserGroups' )->with(
					$this->anything(),
					$this->anything(),
					[ 'sysop' ],
					[],
					$this->anything(),
					$this->callback( static fn ( string $reason ) => str_contains( $reason, $requestLink ) &&
						( $expected === '' || str_contains( $reason, $expected ) ) )
				)->willReturn( [ [ 'sysop' ], [] ] );
			}
		);

		$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'sysop' ] ) );

		$this->assertSame( MirahezeRequestsStatus::Complete->value, $this->getRequestStatus( $id ) );
	}

	public static function provideLinks(): array {
		return [
			'without a discussion link' => [ null, '' ],
			'with a discussion link' => [
				'https://example.org/discussion',
				'[https://example.org/discussion local discussion]',
			],
		];
	}

	public function testRequesterCanComment(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$id = $this->newRequest( $requester );

		[ , $response ] = $this->executeSpecialPage(
			(string)$id,
			new FauxRequest( [ 'wpcomment' => 'A comment', 'wpsubmit-comment' => 1 ], true ),
			'qqx',
			$requester
		);

		$this->assertSame( [ 'A comment' ], $this->getCommentTexts( $id ) );
		$this->assertSame(
			SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$id )->getFullURL(),
			$response->getHeader( 'Location' )
		);
	}

	public function testCommenterCanCommentButOthersCannot(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$post = [ 'wpcomment' => 'From outside', 'wpsubmit-comment' => 1 ];

		[ $html ] = $this->executeSpecialPage(
			(string)$id, new FauxRequest( $post, true ), 'qqx', $this->getTestUser()->getAuthority()
		);
		$this->assertStringContainsString( '(mirahezerequests-nopermission)', $html );
		$this->assertSame( [], $this->getCommentTexts( $id ) );

		$this->setGroupPermissions( 'user', 'comment-requestlocalpermissions', true );
		$this->executeSpecialPage(
			(string)$id, new FauxRequest( $post, true ), 'qqx', $this->getTestUser()->getAuthority()
		);
		$this->assertSame( [ 'From outside' ], $this->getCommentTexts( $id ) );
	}

	public function testEmptyCommentIsRejected(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$id = $this->newRequest( $requester );

		[ $html ] = $this->executeSpecialPage(
			(string)$id,
			new FauxRequest( [ 'wpcomment' => '  ', 'wpsubmit-comment' => 1 ], true ),
			'qqx',
			$requester
		);

		$this->assertStringContainsString( '(htmlform-required)', $html );
		$this->assertSame( [], $this->getCommentTexts( $id ) );
	}

	public function testRequesterHandlingPostsAreRejected(): void {
		$service = $this->createMock( UserGroupAssignmentService::class );
		$service->expects( $this->never() )->method( 'saveChangesToUserGroups' );
		$this->setService( 'UserGroupAssignmentService', $service );
		$requester = $this->getMutableTestUser()->getUser();
		$id = $this->newRequest( $requester );

		foreach ( [
			$this->acceptPost( [ 'sysop' ] ),
			[ 'wpsubmit-decline' => 1, 'wpsubmit-decline-reason' => 'Spam' ],
		] as $post ) {
			$this->executeSpecialPage( (string)$id, new FauxRequest( $post, true ), 'qqx', $requester );
		}

		$this->assertSame( MirahezeRequestsStatus::Pending->value, $this->getRequestStatus( $id ) );
		$this->assertNull( $this->getManager()->getCompletedTimestamp() );
	}

	public function testDecline(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );

		[ , $response ] = $this->executeAsHandler(
			(string)$id,
			[ 'wpsubmit-decline' => 1, 'wpsubmit-decline-reason' => 'Not enough activity' ]
		);

		$manager = $this->getManager();
		$manager->getById( $id );
		$this->assertSame( MirahezeRequestsStatus::Declined->value, $manager->getStatus() );
		$this->assertTrue( $this->getTestSysop()->getUser()->equals( $manager->getCompletedUser() ) );
		$comments = $this->getCommentTexts( $id );
		$this->assertCount( 1, $comments );
		$this->assertStringContainsString( 'Not enough activity', $comments[0] );
		$this->assertSame(
			SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$id )->getFullURL(),
			$response->getHeader( 'Location' )
		);
	}

	public function testHandlingIsLoggedWithALinkToTheRequest(): void {
		$declined = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->executeAsHandler(
			(string)$declined,
			[ 'wpsubmit-decline' => 1, 'wpsubmit-decline-reason' => 'No' ]
		);
		$text = $this->getLogText( 'decline' );
		$this->assertStringContainsString( "#$declined</a>", $text );
		$this->assertStringContainsString( 'RequestLocalPermissionsQueue/' . $declined, $text );

		$accepted = $this->newRequest( $this->getMutableTestUser()->getUser(), [ 'request_permissions' => 'sysop' ] );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop' ], 'remove' => [] ],
			static function ( $service ): void {
				$service->method( 'saveChangesToUserGroups' )->willReturn( [ [ 'sysop' ], [] ] );
			}
		);
		$this->executeAsHandler( (string)$accepted, $this->acceptPost( [ 'sysop' ] ) );
		$text = $this->getLogText( 'accept' );
		$this->assertStringContainsString( "#$accepted</a>", $text );
		$this->assertStringContainsString( 'sysop', $text );
	}

	public function testDeclineRequiresAReason(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );

		[ $html ] = $this->executeAsHandler(
			(string)$id,
			[ 'wpsubmit-decline' => 1, 'wpsubmit-decline-reason' => '' ]
		);

		$this->assertStringContainsString( '(htmlform-required)', $html );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $this->getRequestStatus( $id ) );
	}

	public function testAcceptGrantsTheRightsFromTheCentralWiki(): void {
		$target = $this->getTestUser()->getUser();
		$handler = $this->getTestSysop()->getUser();
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			function ( $service ) use ( $target, $handler, $id ): void {
				$service->expects( $this->once() )->method( 'saveChangesToUserGroups' )->with(
					$this->callback( static fn ( $performer ) => $performer->getUser()->equals( $handler ) ),
					$this->callback( static fn ( $user ) => $user->equals( $target ) ),
					[ 'sysop', 'bureaucrat' ],
					[],
					$this->callback( static fn ( array $expiries ) =>
						array_keys( $expiries ) === [ 'sysop', 'bureaucrat' ] &&
						$expiries['sysop'] !== null &&
						$expiries['sysop'] === $expiries['bureaucrat']
					),
					$this->stringContains( 'Per [[m:Special:RequestLocalPermissionsQueue/' . $id . '|Request]]' )
				)->willReturn( [ [ 'sysop', 'bureaucrat' ], [] ] );
			}
		);

		[ , $response ] = $this->executeAsHandler(
			(string)$id,
			[
				'wpsubmit-accept' => 1,
				'wpsubmit-accept-groups' => [ 'sysop', 'bureaucrat' ],
				'wpsubmit-accept-duration' => '1 month',
			]
		);

		$manager = $this->getManager();
		$manager->getById( $id );
		$this->assertSame( MirahezeRequestsStatus::Complete->value, $manager->getStatus() );
		$this->assertTrue( $this->getTestSysop()->getUser()->equals( $manager->getCompletedUser() ) );
		$this->assertSame(
			SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$id )->getFullURL(),
			$response->getHeader( 'Location' ),
			'The handler stays on the request instead of being sent to Special:UserRights'
		);
		$this->assertCount( 1, $this->getCommentTexts( $id ) );
	}

	public function testHandlersSelectFromTheRequestedGroupsAndTheButtonMatchesTheAction(): void {
		$grant = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$remove = $this->newRequest(
			$this->getMutableTestUser()->getUser(),
			[ 'request_action' => 'remove', 'request_permissions' => 'sysop' ]
		);

		[ $html ] = $this->executeAsHandler( (string)$grant, [] );
		$this->assertStringContainsString( '(requestlocalpermissions-label-accept-groups-grant: ', $html );
		$this->assertStringContainsString( '"name":"wpsubmit-accept-groups[]","value":["sysop","bureaucrat"]', $html );
		$this->assertStringContainsString( '(requestlocalpermissions-label-accept-grant)', $html );
		$this->assertStringNotContainsString( '(requestlocalpermissions-label-accept-remove)', $html );
		$this->assertStringContainsString( 'wpsubmit-accept-duration', $html );

		[ $html ] = $this->executeAsHandler( (string)$remove, [] );
		$this->assertStringContainsString( '(requestlocalpermissions-label-accept-groups-remove: ', $html );
		$this->assertStringContainsString( '(requestlocalpermissions-label-accept-remove)', $html );
		$this->assertStringNotContainsString( '(requestlocalpermissions-label-accept-grant)', $html );
		$this->assertStringContainsString( '"name":"wpsubmit-accept-groups[]","value":["sysop"]', $html );
		$this->assertStringNotContainsString( '"data":"bureaucrat"', $html, 'Only requested groups are offered' );
		$this->assertStringNotContainsString( 'wpsubmit-accept-duration', $html, 'Removals cannot be temporary' );
	}

	public function testHandlerCanApproveOnlySomeOfTheRequestedGroups(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->once() )->method( 'saveChangesToUserGroups' )->with(
					$this->anything(), $this->anything(), [ 'bureaucrat' ], [], $this->anything(), $this->anything()
				)->willReturn( [ [ 'bureaucrat' ], [] ] );
			}
		);

		$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'bureaucrat' ] ) );

		$this->assertSame( MirahezeRequestsStatus::Complete->value, $this->getRequestStatus( $id ) );
		$comments = $this->getCommentTexts( $id );
		$this->assertStringContainsString( 'bureaucrat', $comments[0] );
		$this->assertStringNotContainsString( 'sysop', $comments[0], 'Only the assigned groups are recorded' );
	}

	public function testAtLeastOneGroupMustBeSelected(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->never() )->method( 'saveChangesToUserGroups' );
			}
		);

		[ $html ] = $this->executeAsHandler( (string)$id, $this->acceptPost( [] ) );

		$this->assertStringContainsString( '(htmlform-required)', $html );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $this->getRequestStatus( $id ) );
	}

	public function testGroupsOutsideTheRequestCannotBeAssigned(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser(), [ 'request_permissions' => 'sysop' ] );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->never() )->method( 'saveChangesToUserGroups' );
			}
		);

		$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'sysop', 'bureaucrat' ] ) );

		$this->assertSame( MirahezeRequestsStatus::Pending->value, $this->getRequestStatus( $id ) );
	}

	/** @dataProvider provideInvalidDurations */
	public function testInvalidDurationLeavesTheRequestPending( string $duration ): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->never() )->method( 'saveChangesToUserGroups' );
			}
		);

		[ $html ] = $this->executeAsHandler( (string)$id, [
			'wpsubmit-accept' => 1,
			'wpsubmit-accept-groups' => [ 'sysop', 'bureaucrat' ],
			'wpsubmit-accept-duration' => $duration,
		] );

		$this->assertStringContainsString( '(requestlocalpermissions-error-duration: ' . $duration . ')', $html );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $this->getRequestStatus( $id ) );
	}

	public static function provideInvalidDurations(): array {
		return [
			'gibberish' => [ 'whenever' ],
			'past date' => [ '2001-01-01' ],
		];
	}

	public function testInfiniteDurationIsPermanent(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser(), [ 'request_permissions' => 'sysop' ] );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->once() )->method( 'saveChangesToUserGroups' )->with(
					$this->anything(), $this->anything(), [ 'sysop' ], [], [ 'sysop' => null ], $this->anything()
				)->willReturn( [ [ 'sysop' ], [] ] );
			}
		);

		$this->executeAsHandler( (string)$id, [
			'wpsubmit-accept' => 1,
			'wpsubmit-accept-groups' => [ 'sysop' ],
			'wpsubmit-accept-duration' => 'infinite',
		] );

		$this->assertSame( MirahezeRequestsStatus::Complete->value, $this->getRequestStatus( $id ) );
	}

	public function testPermanentGrantHasNoExpiry(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser(), [ 'request_permissions' => 'sysop' ] );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->once() )->method( 'saveChangesToUserGroups' )->with(
					$this->anything(), $this->anything(), [ 'sysop' ], [], [ 'sysop' => null ], $this->anything()
				)->willReturn( [ [ 'sysop' ], [] ] );
			}
		);

		$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'sysop' ] ) );

		$this->assertSame( MirahezeRequestsStatus::Complete->value, $this->getRequestStatus( $id ) );
	}

	public function testAcceptRemovesTheRightsForRemovalRequests(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser(), [ 'request_action' => 'remove' ] );
		$this->mockAssignmentService(
			[ 'add' => [], 'remove' => [ 'sysop', 'bureaucrat' ] ],
			function ( $service ): void {
				$service->expects( $this->once() )->method( 'saveChangesToUserGroups' )->with(
					$this->anything(), $this->anything(), [], [ 'sysop', 'bureaucrat' ], [], $this->anything()
				)->willReturn( [ [], [ 'sysop', 'bureaucrat' ] ] );
			}
		);

		$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'sysop', 'bureaucrat' ] ) );

		$this->assertSame( MirahezeRequestsStatus::Complete->value, $this->getRequestStatus( $id ) );
	}

	public function testGroupsTheHandlerCannotChangeLeaveTheRequestPending(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->never() )->method( 'saveChangesToUserGroups' );
			}
		);

		[ $html ] = $this->executeAsHandler(
			(string)$id,
			$this->acceptPost( [ 'sysop', 'bureaucrat' ] )
		);

		$this->assertStringContainsString( '(requestlocalpermissions-error-cannotchange: bureaucrat, 1)', $html );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $this->getRequestStatus( $id ) );
	}

	public function testFailedAssignmentReleasesTheRequest(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			static function ( $service ): void {
				$service->method( 'saveChangesToUserGroups' )
					->willThrowException( new RuntimeException( 'Remote wiki down' ) );
			}
		);

		try {
			$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'sysop', 'bureaucrat' ] ) );
			$this->fail( 'The failure must not be swallowed' );
		} catch ( RuntimeException ) {
		}

		$manager = $this->getManager();
		$manager->getById( $id );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $manager->getStatus() );
		$this->assertNull( $manager->getCompletedTimestamp() );
		$this->assertSame( [], $this->getCommentTexts( $id ) );
	}

	public function testHandledRequestsCannotBeHandledAgain(): void {
		$id = $this->newRequest( $this->getMutableTestUser()->getUser() );
		$this->executeAsHandler( (string)$id, [ 'wpsubmit-decline' => 1, 'wpsubmit-decline-reason' => 'No' ] );
		$this->mockAssignmentService(
			[ 'add' => [ 'sysop', 'bureaucrat' ], 'remove' => [] ],
			function ( $service ): void {
				$service->expects( $this->never() )->method( 'saveChangesToUserGroups' );
			}
		);

		$this->executeAsHandler( (string)$id, $this->acceptPost( [ 'sysop', 'bureaucrat' ] ) );

		$this->assertSame( MirahezeRequestsStatus::Declined->value, $this->getRequestStatus( $id ) );
	}

	public function testQueueListsOpenRequestsAndFiltersByWiki(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$this->newRequest( $requester, [ 'request_wiki' => 'firstwiki' ] );
		$this->newRequest( $requester, [ 'request_wiki' => 'secondwiki' ] );

		[ $html ] = $this->executeAsHandler( '', [] );
		$this->assertStringContainsString( 'firstwiki', $html );
		$this->assertStringContainsString( 'secondwiki', $html );

		[ $html ] = $this->executeSpecialPage(
			'', new FauxRequest( [ 'wiki' => 'secondwiki' ] ), 'qqx', $this->getTestSysop()->getAuthority()
		);
		$this->assertStringContainsString( 'secondwiki', $html );
		$this->assertStringNotContainsString( 'firstwiki', $html );
	}

	public function testClosedTabListsOnlyHandledRequests(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$open = $this->newRequest( $requester, [ 'request_wiki' => 'openwiki' ] );
		$closed = $this->newRequest( $requester, [ 'request_wiki' => 'closedwiki' ] );
		$manager = $this->getManager();
		$manager->getById( $closed );
		$manager->resolve( MirahezeRequestsStatus::Declined->value, $this->getTestSysop()->getUser() );

		[ $html ] = $this->executeSpecialPage(
			'', new FauxRequest( [ 'type' => 'closed' ] ), 'qqx', $this->getTestSysop()->getAuthority()
		);

		$this->assertStringContainsString( 'closedwiki', $html );
		$this->assertStringNotContainsString( 'openwiki', $html );
		$this->assertNotSame( $open, $closed );
	}

	public function testFilteringRedirectsSoPagingKeepsTheFilter(): void {
		[ , $response ] = $this->executeAsHandler( '', [ 'wiki' => 'secondwiki', 'username' => 'Someone' ] );

		$location = $response->getHeader( 'Location' );
		$this->assertStringContainsString( 'wiki=secondwiki', $location );
		$this->assertStringContainsString( 'username=Someone', $location );
	}
}
