<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Tests\Integration;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserNotLoggedIn;
use MediaWiki\Logging\DatabaseLogEntry;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\Specials\SpecialRequestLocalPermissions;
use SpecialPageTestBase;

/**
 * @group Database
 * @covers \Miraheze\MirahezeRequests\Specials\SpecialRequestLocalPermissions
 */
class SpecialRequestLocalPermissionsTest extends SpecialPageTestBase {

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( 'MirahezeRequestsLocalPermissions', [ 'sysop', 'bureaucrat' ] );
		$this->overrideConfigValue( MainConfigNames::LocalDatabases, [ 'examplewiki' ] );
	}

	/** @inheritDoc */
	protected function newSpecialPage(): SpecialPage {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'RequestLocalPermissions' );
	}

	private function submitAs( UserIdentity $user, array $data ): array {
		/** @var SpecialRequestLocalPermissions $page */
		$page = $this->newSpecialPage();
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $user );
		$page->setContext( $context );

		return [ $page, $page->onSubmit( $data ) ];
	}

	private function newData( array $overrides = [] ): array {
		return array_merge( [
			'wiki' => WikiMap::getCurrentWikiId(),
			'for' => 'self',
			'username' => '',
			'action' => 'grant',
			'permissions' => [ 'sysop' ],
			'link' => '',
			'reason' => 'Please',
		], $overrides );
	}

	private function countRequests(): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'localpermissions_requests' )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function postAsUser( array $postData ): string {
		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( $postData, true ),
			'qqx',
			$this->getTestUser()->getAuthority()
		);
		return $html;
	}

	public function testRequiresLogin(): void {
		$this->expectException( UserNotLoggedIn::class );
		$this->executeSpecialPage( '', null, 'qqx' );
	}

	public function testFormOffersMultiplePermissionsAndTheLinkBeforeTheReason(): void {
		[ $html ] = $this->executeSpecialPage(
			'', new FauxRequest(), 'qqx', $this->getTestUser()->getAuthority()
		);

		$this->assertStringContainsString( '(requestlocalpermissions-permissions)', $html );
		$this->assertStringContainsString( "type='checkbox'", $html );
		$this->assertStringContainsString( '(group-sysop)', $html );
		$this->assertStringContainsString( '(group-bureaucrat)', $html );
		$this->assertStringNotContainsString( '(group-checkuser)', $html, 'Only configured groups are offered' );
		$this->assertLessThan(
			strpos( $html, '(requestlocalpermissions-reason)' ),
			strpos( $html, '(requestlocalpermissions-link)' )
		);
	}

	public function testLocalWikiAndUnknownWikisAreRejected(): void {
		$html = $this->postAsUser( [ 'wpwiki' => WikiMap::getCurrentWikiId(), 'wpreason' => 'Please' ] );
		$this->assertStringContainsString( '(requestlocalpermissions-invalid-wiki)', $html );

		$html = $this->postAsUser( [ 'wpwiki' => 'nosuchwiki', 'wpreason' => 'Please' ] );
		$this->assertStringContainsString( '(requestlocalpermissions-invalid-wiki)', $html );

		$html = $this->postAsUser( [ 'wpwiki' => 'examplewiki', 'wpreason' => 'Please' ] );
		$this->assertStringNotContainsString( '(requestlocalpermissions-invalid-wiki)', $html );
	}

	/** @dataProvider provideLinks */
	public function testLinkMustBeEmptyOrHttp( string $link, bool $valid ): void {
		$html = $this->postAsUser( [ 'wpwiki' => 'examplewiki', 'wplink' => $link, 'wpreason' => 'Please' ] );

		if ( $valid ) {
			$this->assertStringNotContainsString( '(requestlocalpermissions-invalid-link)', $html );
		} else {
			$this->assertStringContainsString( '(requestlocalpermissions-invalid-link)', $html );
		}
	}

	public static function provideLinks(): array {
		return [
			'none' => [ '', true ],
			'https' => [ 'https://example.org/wiki/Discussion', true ],
			'http' => [ 'http://example.org/wiki/Discussion', true ],
			'javascript' => [ 'javascript:alert(1)', false ],
			'protocol-relative' => [ '//example.org/wiki/Discussion', false ],
			'text' => [ 'the village pump', false ],
		];
	}

	public function testAtLeastOnePermissionIsRequired(): void {
		$html = $this->postAsUser( [ 'wpwiki' => 'examplewiki', 'wpreason' => 'Please' ] );

		$this->assertStringContainsString( '(htmlform-required)', $html );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testReasonIsRequired(): void {
		$html = $this->postAsUser( [
			'wpwiki' => 'examplewiki',
			'wppermissions' => [ 'sysop' ],
			'wpreason' => '',
		] );

		$this->assertStringContainsString( '(htmlform-required)', $html );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testSubmissionStoresTheRequestForTheRequesterByDefault(): void {
		$requester = $this->getMutableTestUser()->getUser();

		[ , $status ] = $this->submitAs( $requester, $this->newData( [
			'permissions' => [ 'sysop', 'bureaucrat' ],
			'link' => 'https://example.org/discussion',
		] ) );

		$this->assertStatusGood( $status );
		$manager = $this->getServiceContainer()->get( 'RequestLocalPermissionsManager' );
		$id = (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'MAX(request_id)' )
			->from( 'localpermissions_requests' )
			->caller( __METHOD__ )
			->fetchField();
		$manager->getById( $id );

		$this->assertTrue( $requester->equals( $manager->getRequester() ) );
		$this->assertSame( $requester->getName(), $manager->getUsername() );
		$this->assertSame( WikiMap::getCurrentWikiId(), $manager->getWiki() );
		$this->assertSame( 'grant', $manager->getAction() );
		$this->assertSame( [ 'sysop', 'bureaucrat' ], $manager->getPermissions() );
		$this->assertSame( 'https://example.org/discussion', $manager->getLink() );
		$this->assertSame( 'Please', $manager->getReason() );
		$this->assertSame( MirahezeRequestsStatus::Pending->value, $manager->getStatus() );
	}

	public function testFormHasNoTemporaryOption(): void {
		[ $html ] = $this->executeSpecialPage(
			'', new FauxRequest(), 'qqx', $this->getTestUser()->getAuthority()
		);

		$this->assertStringNotContainsString( 'wptemporary', $html );
		$this->assertStringNotContainsString( 'wpduration', $html );
	}

	public function testRequestWithoutALinkStoresNone(): void {
		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData() );
		$this->assertStatusGood( $status );

		$row = $this->getDb()->newSelectQueryBuilder()
			->select( 'request_link' )
			->from( 'localpermissions_requests' )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertNull( $row->request_link );
	}

	public function testRequestForAnotherUserUsesTheirName(): void {
		$target = $this->getTestUser()->getUser();

		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData( [
			'for' => 'other',
			'username' => $target->getName(),
		] ) );

		$this->assertStatusGood( $status );
		$this->assertSame(
			$target->getName(),
			$this->getDb()->newSelectQueryBuilder()
				->select( 'request_username' )
				->from( 'localpermissions_requests' )
				->caller( __METHOD__ )
				->fetchField()
		);
	}

	public function testGroupsTheUserAlreadyHasCannotBeRequested(): void {
		$sysop = $this->getTestSysop()->getUser();

		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData( [
			'for' => 'other',
			'username' => $sysop->getName(),
			'permissions' => [ 'sysop', 'bureaucrat' ],
		] ) );

		$this->assertStatusError( 'requestlocalpermissions-error-hasgroups', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testOnlyGroupsTheUserLacksCanBeRequested(): void {
		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData( [
			'for' => 'other',
			'username' => $this->getTestSysop()->getUser()->getName(),
			'permissions' => [ 'interface-admin' ],
		] ) );

		$this->assertStatusGood( $status );
		$this->assertSame( 1, $this->countRequests() );
	}

	public function testGroupsTheUserLacksCannotBeRemoved(): void {
		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData( [
			'action' => 'remove',
			'permissions' => [ 'sysop' ],
		] ) );

		$this->assertStatusError( 'requestlocalpermissions-error-lacksgroups', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testGroupsTheUserHasCanBeRemoved(): void {
		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData( [
			'for' => 'other',
			'username' => $this->getTestSysop()->getUser()->getName(),
			'action' => 'remove',
			'permissions' => [ 'sysop' ],
		] ) );

		$this->assertStatusGood( $status );
		$this->assertSame( 1, $this->countRequests() );
	}

	public function testUserMustExistOnTheWiki(): void {
		[ , $status ] = $this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData( [
			'for' => 'other',
			'username' => 'No such user ' . mt_rand( 1, 1000000 ),
		] ) );

		$this->assertStatusError( 'requestlocalpermissions-error-nouser', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testDuplicateOpenRequestIsRejected(): void {
		$requester = $this->getMutableTestUser()->getUser();
		$data = $this->newData( [ 'permissions' => [ 'sysop', 'bureaucrat' ] ] );

		[ , $first ] = $this->submitAs( $requester, $data );
		[ , $second ] = $this->submitAs( $requester, $data );

		$this->assertStatusGood( $first );
		$this->assertStatusError( 'requestlocalpermissions-error-duplicate', $second );
		$this->assertSame( 1, $this->countRequests() );
	}

	public function testDifferentPermissionsAreNotDuplicates(): void {
		$requester = $this->getMutableTestUser()->getUser();

		[ , $first ] = $this->submitAs( $requester, $this->newData( [ 'permissions' => [ 'sysop' ] ] ) );
		[ , $second ] = $this->submitAs( $requester, $this->newData( [ 'permissions' => [ 'bureaucrat' ] ] ) );

		$this->assertStatusGood( $first );
		$this->assertStatusGood( $second );
		$this->assertSame( 2, $this->countRequests() );
	}

	public function testSubmissionIsLoggedWithALinkToTheRequest(): void {
		$this->submitAs( $this->getMutableTestUser()->getUser(), $this->newData() );
		$id = (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'MAX(request_id)' )
			->from( 'localpermissions_requests' )
			->caller( __METHOD__ )
			->fetchField();

		$row = $this->getDb()->newSelectQueryBuilder()
			->queryInfo( DatabaseLogEntry::getSelectQueryData() )
			->where( [ 'log_type' => 'requestlocalpermissions', 'log_action' => 'request' ] )
			->caller( __METHOD__ )
			->fetchRow();
		$this->assertNotFalse( $row );

		$formatter = $this->getServiceContainer()->getLogFormatterFactory()
			->newFromEntry( DatabaseLogEntry::newFromRow( $row ) );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setLanguage( 'qqx' );
		$formatter->setContext( $context );
		$text = $formatter->getActionText();

		$this->assertStringContainsString( '(logentry-requestlocalpermissions-request: ', $text );
		$this->assertStringContainsString( "#$id</a>", $text );
		$this->assertStringContainsString( 'RequestLocalPermissionsQueue/' . $id, $text );
		$this->assertStringContainsString( '@' . WikiMap::getCurrentWikiId(), $text );
	}
}
