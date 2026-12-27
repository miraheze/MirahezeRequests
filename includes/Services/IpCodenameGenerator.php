<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Services;

use MediaWiki\Config\ServiceOptions;
use Miraheze\MirahezeRequests\ConfigNames;
use Psr\Log\LoggerInterface;

/**
 * Generates deterministic, IP-based codenames using HMAC-SHA-256 so handlers
 * without PII access can correlate requests from the same subnet or IP.
 */
class IpCodenameGenerator {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::CodenameSecret,
		ConfigNames::CodenameWordLists,
	];

	private const string DEFAULT_WORD_LIST_DIR = __DIR__ . '/../../data/codenames';

	private const array DEFAULT_WORD_LIST_FILES = [
		'adjective1' => self::DEFAULT_WORD_LIST_DIR . '/adjective1.txt',
		'adjective2' => self::DEFAULT_WORD_LIST_DIR . '/adjective2.txt',
		'noun' => self::DEFAULT_WORD_LIST_DIR . '/noun.txt',
	];

	private const string IPV4_MAPPED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

	/**
	 * @var ?array{
	 *   adjective1:non-empty-list<string>,
	 *   adjective2:non-empty-list<string>,
	 *   noun:non-empty-list<string>
	 * }
	 */
	private ?array $wordLists = null;

	private bool $wordListsFailed = false;

	public function __construct(
		private readonly ServiceOptions $options,
		private readonly LoggerInterface $logger,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * @return ?string Null when codenames are disabled, the IP is empty/invalid,
	 *   or a configured word list could not be loaded.
	 */
	public function generate( string $ip ): ?string {
		$secret = $this->options->get( ConfigNames::CodenameSecret );
		if ( !is_string( $secret ) || $secret === '' ) {
			return null;
		}

		$prefixes = $this->extractPrefixes( $ip );
		if ( $prefixes === null ) {
			return null;
		}

		$wordLists = $this->getWordLists();
		if ( $wordLists === null ) {
			return null;
		}

		[ $subnetInput, $hostInput ] = $prefixes;
		$subnetHash = hash_hmac( 'sha256', $subnetInput, $secret, true );
		$hostHash = hash_hmac( 'sha256', $hostInput, $secret, true );

		return ucfirst( $this->selectWord( $subnetHash, 0, $wordLists['adjective1'] ) )
			. ucfirst( $this->selectWord( $subnetHash, 4, $wordLists['adjective2'] ) )
			. ucfirst( $this->selectWord( $hostHash, 0, $wordLists['noun'] ) );
	}

	/**
	 * @return ?array{0:string,1:string} Domain-separated subnet and host inputs for HMAC
	 */
	private function extractPrefixes( string $ip ): ?array {
		$trimmed = trim( $ip );
		if ( $trimmed === '' || filter_var( $trimmed, FILTER_VALIDATE_IP ) === false ) {
			return null;
		}

		$packed = inet_pton( $trimmed );
		if ( $packed === false ) {
			return null;
		}

		// Unwrap IPv4-mapped IPv6 addresses so they share the IPv4 codename and prefix lengths.
		if ( strlen( $packed ) === 16 && str_starts_with( $packed, self::IPV4_MAPPED_PREFIX ) ) {
			$packed = substr( $packed, 12 );
		}

		if ( strlen( $packed ) === 4 ) {
			// IPv4: /24 for adjectives, /32 for noun
			return [
				'v4:subnet:' . substr( $packed, 0, 3 ),
				'v4:host:' . $packed,
			];
		}

		// IPv6: /48 for adjectives, /64 for noun
		return [
			'v6:subnet:' . substr( $packed, 0, 6 ),
			'v6:host:' . substr( $packed, 0, 8 ),
		];
	}

	/**
	 * @param string $hash Raw binary HMAC-SHA-256 digest
	 * @param int $offset Byte offset into $hash
	 * @param non-empty-list<string> $words
	 */
	private function selectWord( string $hash, int $offset, array $words ): string {
		// Mask to 31 bits so the integer is non-negative on both 32-bit and 64-bit PHP.
		$value = ( ( ord( $hash[$offset] ) & 0x7f ) << 24 )
			| ( ord( $hash[$offset + 1] ) << 16 )
			| ( ord( $hash[$offset + 2] ) << 8 )
			| ord( $hash[$offset + 3] );

		return $words[$value % count( $words )];
	}

	/**
	 * @return ?array{
	 *   adjective1:non-empty-list<string>,
	 *   adjective2:non-empty-list<string>,
	 *   noun:non-empty-list<string>
	 * }
	 */
	private function getWordLists(): ?array {
		if ( $this->wordLists !== null ) {
			return $this->wordLists;
		}
		if ( $this->wordListsFailed ) {
			return null;
		}

		$configured = $this->options->get( ConfigNames::CodenameWordLists );
		if ( !is_array( $configured ) ) {
			$configured = [];
		}

		$adjective1 = $this->loadWordList(
			$configured, 'adjective1', self::DEFAULT_WORD_LIST_FILES['adjective1']
		);
		$adjective2 = $this->loadWordList(
			$configured, 'adjective2', self::DEFAULT_WORD_LIST_FILES['adjective2']
		);
		$noun = $this->loadWordList(
			$configured, 'noun', self::DEFAULT_WORD_LIST_FILES['noun']
		);
		if ( $adjective1 === null || $adjective2 === null || $noun === null ) {
			$this->wordListsFailed = true;
			return null;
		}

		$this->wordLists = [
			'adjective1' => $adjective1,
			'adjective2' => $adjective2,
			'noun' => $noun,
		];

		return $this->wordLists;
	}

	/**
	 * @return ?non-empty-list<string>
	 */
	private function loadWordList( array $configured, string $key, string $defaultPath ): ?array {
		$override = $configured[$key] ?? null;
		$path = is_string( $override ) && $override !== '' ? $override : $defaultPath;

		if ( !is_file( $path ) || !is_readable( $path ) ) {
			$this->logger->error(
				'Codename word list file is missing or unreadable: {path}',
				[ 'path' => $path ]
			);
			return null;
		}

		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( $lines === false ) {
			$this->logger->error(
				'Failed to read codename word list file: {path}',
				[ 'path' => $path ]
			);
			return null;
		}

		$words = array_values( array_filter(
			array_map( 'trim', $lines ),
			static fn ( string $word ): bool => $word !== ''
		) );

		if ( $words === [] ) {
			$this->logger->error(
				'Codename word list file is empty: {path}',
				[ 'path' => $path ]
			);
			return null;
		}

		return $words;
	}
}
