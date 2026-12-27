<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Hooks\Handlers;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;

class Installer implements LoadExtensionSchemaUpdatesHook {

	/** @inheritDoc */
	public function onLoadExtensionSchemaUpdates( $updater ): void {
		$dir = __DIR__ . '/../../../sql';
		$dbType = $updater->getDB()->getType();

		// account_requests lives on the virtual-mirahezerequests domain.
		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-mirahezerequests',
			'addTable',
			'account_requests',
			"$dir/$dbType/tables-generated.sql",
			true,
		] );

		// localpermissions_requests lives on the virtual-mirahezerequests domain.
		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-mirahezerequests',
			'addTable',
			'localpermissions_requests',
			"$dir/$dbType/patch-localpermissions_requests.sql",
			true,
		] );
	}
}
