<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Tests\Unit;

use MediaWiki\Config\ServiceOptions;
use MediaWikiUnitTestCase;
use Miraheze\MirahezeRequests\ConfigNames;
use Miraheze\MirahezeRequests\Services\IpCodenameGenerator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @covers \Miraheze\MirahezeRequests\Services\IpCodenameGenerator
 */
class IpCodenameGeneratorTest extends MediaWikiUnitTestCase {

	private function newGenerator(
		string $secret,
		array $wordLists,
		LoggerInterface $logger
	): IpCodenameGenerator {
		return new IpCodenameGenerator(
			new ServiceOptions(
				IpCodenameGenerator::CONSTRUCTOR_OPTIONS,
				[
					ConfigNames::CodenameSecret => $secret,
					ConfigNames::CodenameWordLists => $wordLists,
				]
			),
			$logger
		);
	}

	/**
	 * @return list<string>
	 */
	private function splitPascalWords( string $codename ): array {
		$parts = preg_split( '/(?=[A-Z])/', $codename, -1, PREG_SPLIT_NO_EMPTY );
		$this->assertIsArray( $parts );
		return $parts;
	}

	public function testReturnsNullWhenSecretIsEmpty(): void {
		$generator = $this->newGenerator( '', [], new NullLogger() );

		$this->assertNull( $generator->generate( '192.0.2.1' ) );
		$this->assertNull( $generator->generate( '2001:db8::1' ) );
	}

	/** @dataProvider provideInvalidIps */
	public function testReturnsNullForEmptyOrInvalidIp( string $ip ): void {
		$generator = $this->newGenerator( 'unit-test-secret', [], new NullLogger() );

		$this->assertNull( $generator->generate( $ip ) );
	}

	public static function provideInvalidIps(): array {
		return [
			'empty' => [ '' ],
			'whitespace' => [ '   ' ],
			'non-ip text' => [ 'not-an-ip' ],
			'out of range ipv4' => [ '999.999.999.999' ],
			'cidr notation' => [ '2001:db8::/48' ],
		];
	}

	public function testIsDeterministicAndDependsOnSecret(): void {
		$first = $this->newGenerator( 'secret-alpha', [], new NullLogger() );
		$second = $this->newGenerator( 'secret-beta', [], new NullLogger() );

		$codename = $first->generate( '192.0.2.42' );
		$this->assertIsString( $codename );
		$this->assertMatchesRegularExpression( '/^[A-Z][a-z]+[A-Z][a-z]+[A-Z][a-z]+$/', $codename );
		$this->assertSame( $codename, $first->generate( '192.0.2.42' ) );
		$this->assertNotSame( $codename, $second->generate( '192.0.2.42' ) );
	}

	public function testIpv4PrefixGranularity(): void {
		$generator = $this->newGenerator( 'ipv4-prefix-secret', [], new NullLogger() );

		$ipA = $generator->generate( '192.0.2.1' );
		$ipB = $generator->generate( '192.0.2.2' );
		$ipOtherSubnet = $generator->generate( '192.0.3.1' );

		$this->assertIsString( $ipA );
		$this->assertIsString( $ipB );
		$this->assertIsString( $ipOtherSubnet );

		$wordsA = $this->splitPascalWords( $ipA );
		$wordsB = $this->splitPascalWords( $ipB );
		$wordsOther = $this->splitPascalWords( $ipOtherSubnet );

		$this->assertCount( 3, $wordsA );
		$this->assertSame(
			[ $wordsA[0], $wordsA[1] ],
			[ $wordsB[0], $wordsB[1] ],
			'IPv4 addresses in the same /24 share both adjectives'
		);
		$this->assertNotSame(
			$wordsA[2],
			$wordsB[2],
			'Distinct IPv4 /32 hosts in the same /24 get distinct nouns'
		);
		$this->assertNotSame(
			[ $wordsA[0], $wordsA[1] ],
			[ $wordsOther[0], $wordsOther[1] ],
			'IPv4 addresses in different /24 subnets get different adjectives'
		);
	}

	public function testIpv6PrefixGranularityAndCanonicalization(): void {
		$generator = $this->newGenerator( 'ipv6-prefix-secret', [], new NullLogger() );

		$hostA = $generator->generate( '2001:db8:abcd:0001::1' );
		$hostSame64 = $generator->generate( '2001:db8:abcd:0001::ffff' );
		$hostExpanded = $generator->generate( '2001:0db8:abcd:0001:0000:0000:0000:0001' );
		$hostOther64 = $generator->generate( '2001:db8:abcd:0002::1' );
		$hostOther48 = $generator->generate( '2001:db8:abce:0001::1' );

		$this->assertIsString( $hostA );
		$this->assertIsString( $hostOther64 );
		$this->assertIsString( $hostOther48 );

		$this->assertSame( $hostA, $hostSame64, 'IPv6 addresses in the same /64 share the same codename' );
		$this->assertSame( $hostA, $hostExpanded, 'Equivalent IPv6 representations share the same codename' );

		$wordsA = $this->splitPascalWords( $hostA );
		$wordsOther64 = $this->splitPascalWords( $hostOther64 );
		$wordsOther48 = $this->splitPascalWords( $hostOther48 );

		$this->assertSame(
			[ $wordsA[0], $wordsA[1] ],
			[ $wordsOther64[0], $wordsOther64[1] ],
			'IPv6 addresses in the same /48 share both adjectives'
		);
		$this->assertNotSame(
			$wordsA[2],
			$wordsOther64[2],
			'IPv6 addresses in different /64 subnets get different nouns'
		);
		$this->assertNotSame(
			[ $wordsA[0], $wordsA[1] ],
			[ $wordsOther48[0], $wordsOther48[1] ],
			'IPv6 addresses in different /48 subnets get different adjectives'
		);
	}

	public function testIpv4MappedIpv6MatchesIpv4(): void {
		$generator = $this->newGenerator( 'mapped-secret', [], new NullLogger() );

		$this->assertSame(
			$generator->generate( '192.0.2.42' ),
			$generator->generate( '::ffff:192.0.2.42' )
		);
	}

	public function testCustomWordListOverrides(): void {
		$adj1File = tempnam( sys_get_temp_dir(), 'mr-adj1-' );
		$adj2File = tempnam( sys_get_temp_dir(), 'mr-adj2-' );
		$nounFile = tempnam( sys_get_temp_dir(), 'mr-noun-' );
		$this->assertIsString( $adj1File );
		$this->assertIsString( $adj2File );
		$this->assertIsString( $nounFile );

		try {
			file_put_contents( $adj1File, "  active \n\n" );
			file_put_contents( $adj2File, "\nalpine\r\n" );
			file_put_contents( $nounFile, "aardvark\n" );

			$fullOverride = $this->newGenerator(
				'override-secret',
				[
					'adjective1' => $adj1File,
					'adjective2' => $adj2File,
					'noun' => $nounFile,
				],
				new NullLogger()
			);
			$this->assertSame( 'ActiveAlpineAardvark', $fullOverride->generate( '192.0.2.1' ) );

			$defaultGenerator = $this->newGenerator( 'override-secret', [], new NullLogger() );
			$defaultWords = $this->splitPascalWords( (string)$defaultGenerator->generate( '192.0.2.1' ) );

			$partialOverride = $this->newGenerator(
				'override-secret',
				[ 'noun' => $nounFile ],
				new NullLogger()
			);
			$this->assertSame(
				$defaultWords[0] . $defaultWords[1] . 'Aardvark',
				$partialOverride->generate( '192.0.2.1' )
			);
		} finally {
			unlink( $adj1File );
			unlink( $adj2File );
			unlink( $nounFile );
		}
	}

	public function testMissingWordListOverrideLogsErrorAndReturnsNull(): void {
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )->method( 'error' );

		$generator = $this->newGenerator(
			'missing-file-secret',
			[ 'noun' => sys_get_temp_dir() . '/miraheze-requests-nonexistent-wordlist.txt' ],
			$logger
		);

		$this->assertNull( $generator->generate( '192.0.2.1' ) );
		// Subsequent calls reuse the cached failure state without logging repeatedly.
		$this->assertNull( $generator->generate( '192.0.2.2' ) );
	}

	public function testEmptyWordListOverrideLogsErrorAndReturnsNull(): void {
		$emptyFile = tempnam( sys_get_temp_dir(), 'mr-empty-' );
		$this->assertIsString( $emptyFile );

		try {
			file_put_contents( $emptyFile, "   \n\n\t\n" );

			$logger = $this->createMock( LoggerInterface::class );
			$logger->expects( $this->once() )->method( 'error' );

			$generator = $this->newGenerator(
				'empty-file-secret',
				[ 'adjective1' => $emptyFile ],
				$logger
			);

			$this->assertNull( $generator->generate( '192.0.2.1' ) );
		} finally {
			unlink( $emptyFile );
		}
	}
}
