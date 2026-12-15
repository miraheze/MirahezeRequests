<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Notifications;

use MediaWiki\Extension\Notifications\DiscussionParser;
use MediaWiki\Extension\Notifications\Formatters\EchoEventPresentationModel;
use MediaWiki\Language\RawMessage;
use MediaWiki\Message\Message;

class EchoRequestPresentationModel extends EchoEventPresentationModel {

	/** @inheritDoc */
	public function getIconType(): string {
		return match ( $this->type ) {
			'requestlocalpermissions-request-comment' => 'chat',
			default => 'global',
		};
	}

	/** @inheritDoc */
	public function getHeaderMessage(): Message {
		return $this->msg(
			'requestlocalpermissions-notification-header-' . str_replace( 'requestlocalpermissions-', '', $this->type ),
			$this->event->getExtraParam( 'request-id' )
		);
	}

	/** @inheritDoc */
	public function getBodyMessage(): Message {
		if ( $this->type === 'requestlocalpermissions-new-request' ) {
			return $this->msg( 'requestlocalpermissions-notification-body-new-request',
				DiscussionParser::getTextSnippet( $this->event->getExtraParam( 'reason' ), $this->language ),
				$this->event->getExtraParam( 'requester' ),
				$this->event->getExtraParam( 'wiki' )
			);
		}

		return new RawMessage( '$1', [
			DiscussionParser::getTextSnippet( $this->event->getExtraParam( 'comment' ), $this->language ),
		] );
	}

	/** @inheritDoc */
	public function getPrimaryLink(): false {
		return false;
	}

	/** @inheritDoc */
	public function getSecondaryLinks(): array {
		return [ [
			'url' => $this->event->getExtraParam( 'request-url' ),
			'label' => $this->msg( 'requestlocalpermissions-notification-visit-request' )->text(),
			'prioritized' => true,
		] ];
	}
}
