<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Logging;

use MediaWiki\Logging\LogFormatter;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;
use Wikimedia\Message\ScalarParam;

class RequestLocalPermissionsLogFormatter extends LogFormatter {

	public const string TYPE_REQUEST_LINK = 'request-link';

	/** @inheritDoc */
	protected function formatParameterValue( mixed $type, mixed $value ): mixed {
		return match ( $type ) {
			self::TYPE_REQUEST_LINK => $this->formatRequestLink( (int)$value ),
			default => parent::formatParameterValue( $type, $value ),
		};
	}

	private function formatRequestLink( int $requestID ): ScalarParam|string {
		$title = SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$requestID );
		$link = $this->makePageLink( $title, [], "#$requestID" );

		return $this->plaintext ? $link : Message::rawParam( $link );
	}
}
