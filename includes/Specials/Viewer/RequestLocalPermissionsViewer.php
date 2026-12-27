<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Specials\Viewer;

use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Linker\Linker;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\UserGroupAssignmentService;
use MediaWiki\User\UserGroupAssignmentServiceBase;
use MediaWiki\User\UserGroupManagerFactory;
use Miraheze\MirahezeRequests\FieldValidator;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\OOUIHTMLFormTabs;
use Miraheze\MirahezeRequests\Requests\RequestLocalPermissionsManager;
use Wikimedia\Timestamp\ConvertibleTimestamp;

class RequestLocalPermissionsViewer extends RequestViewer {

	public function __construct(
		private readonly IContextSource $context,
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly UserGroupAssignmentService $userGroupAssignmentService,
		private readonly RequestLocalPermissionsManager $requestManager,
	) {
	}

	/** @inheritDoc */
	public function getFormDescriptor(): array {
		if ( !$this->requestManager->exists() ) {
			$this->context->getOutput()->addHTML(
				Html::errorBox( $this->context->msg( 'mirahezerequests-notfound' )->escaped() )
			);
			return [];
		}

		if ( !$this->canComment() ) {
			$this->context->getOutput()->addHTML(
				Html::errorBox( $this->context->msg( 'mirahezerequests-nopermission' )->escaped() )
			);
			return [];
		}

		$requester = $this->requestManager->getRequester();
		$language = $this->context->getLanguage();
		$user = $this->context->getUser();

		$formDescriptor = [
			'wiki' => [
				'label-message' => 'requestlocalpermissions-wiki',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->requestManager->getWiki(),
			],
			'username' => [
				'label-message' => 'requestlocalpermissions-username',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->requestManager->getUsername(),
			],
			'action' => [
				'label-message' => 'requestlocalpermissions-action',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->context->msg(
					'requestlocalpermissions-action-' . $this->requestManager->getAction()
				)->text(),
			],
			'permissions' => [
				'label-message' => 'requestlocalpermissions-permissions',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $language->commaList(
					array_map( $language->getGroupName( ... ), $this->requestManager->getPermissions() )
				),
			],
		];

		$link = $this->requestManager->getLink();
		if ( $link !== null ) {
			$formDescriptor['link'] = [
				'label-message' => 'requestlocalpermissions-link',
				'type' => 'info',
				'section' => 'details',
				'default' => Html::element(
					'a',
					[ 'href' => $link, 'class' => 'external', 'rel' => 'nofollow' ],
					$link
				),
				'raw' => true,
			];
		}

		$formDescriptor += [
			'requester' => [
				'label-message' => 'mirahezerequests-label-requester',
				'type' => 'info',
				'section' => 'details',
				'default' => htmlspecialchars( $requester->getName() ) .
					Linker::userToolLinks( $requester->getId(), $requester->getName() ),
				'raw' => true,
			],
			'requestedDate' => [
				'label-message' => 'mirahezerequests-label-requested-date',
				'type' => 'info',
				'section' => 'details',
				'default' => $language->userTimeAndDate( $this->requestManager->getTimestamp(), $user ),
			],
			'reason' => [
				'label-message' => 'requestlocalpermissions-reason',
				'type' => 'textarea',
				'rows' => 4,
				'readonly' => true,
				'section' => 'details',
				'default' => $this->requestManager->getReason(),
			],
			'status' => [
				'label-message' => 'mirahezerequests-label-status',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->context->msg(
					'mirahezerequests-status-' . $this->requestManager->getStatus()
				)->text(),
			],
		];

		$completedTimestamp = $this->requestManager->getCompletedTimestamp();
		if ( $completedTimestamp !== null ) {
			$formDescriptor['completedDate'] = [
				'label-message' => 'mirahezerequests-label-completed-date',
				'type' => 'info',
				'section' => 'details',
				'default' => $language->userTimeAndDate( $completedTimestamp, $user ),
			];
		}

		$completedUser = $this->requestManager->getCompletedUser();
		if ( $completedUser ) {
			$formDescriptor['donetby'] = [
				'label-message' => 'mirahezerequests-label-donetby',
				'type' => 'info',
				'section' => 'details',
				'default' => htmlspecialchars( $completedUser->getName() ) .
					Linker::userToolLinks( $completedUser->getId(), $completedUser->getName() ),
				'raw' => true,
			];
		}

		foreach ( $this->requestManager->getComments() as $comment ) {
			$formDescriptor['comment-' . $comment['id']] = [
				'type' => 'textarea',
				'readonly' => true,
				'section' => 'comments',
				'rows' => 4,
				'label-message' => [
					'requestlocalpermissions-header-comment-withtimestamp',
					$comment['user']->getName(),
					$language->userTimeAndDate( $comment['timestamp'], $user ),
				],
				'default' => $comment['comment'],
			];
		}

		$formDescriptor += [
			'comment' => [
				'type' => 'textarea',
				'rows' => 4,
				'label-message' => 'requestlocalpermissions-label-comment',
				'section' => 'comments',
				'maxlength' => FieldValidator::MAX_TEXT_LENGTH,
				'validation-callback' => $this->isValidComment( ... ),
			],
			'submit-comment' => [
				'type' => 'submit',
				'buttonlabel-message' => 'requestlocalpermissions-label-add-comment',
				'section' => 'comments',
			],
		];

		if ( !$this->isHandler() || $this->requestManager->getStatus() !== MirahezeRequestsStatus::Pending->value ) {
			return $formDescriptor;
		}

		$handling = [
			'handle-info' => [
				'type' => 'info',
				'default' => $this->getGroupsInfo(),
				'raw' => true,
				'section' => 'handling',
			],
			'submit-accept-groups' => [
				'type' => 'multiselect',
				'label-message' => [
					'requestlocalpermissions-label-accept-groups-' . $this->requestManager->getAction(),
					$this->requestManager->getUsername(),
					$this->requestManager->getWiki(),
				],
				'options-messages' => $this->getRequestedGroupOptions(),
				'default' => $this->requestManager->getPermissions(),
				'section' => 'handling',
				'validation-callback' => $this->isValidGroups( ... ),
			],
		];

		if ( $this->requestManager->getAction() === 'grant' ) {
			$handling['submit-accept-duration'] = [
				'type' => 'text',
				'label-message' => 'requestlocalpermissions-label-accept-duration',
				'help-message' => 'requestlocalpermissions-label-accept-duration-help',
				'section' => 'handling',
				'maxlength' => 255,
			];
		}

		return $formDescriptor + $handling + [
			'submit-accept' => [
				'type' => 'submit',
				'buttonlabel-message' => 'requestlocalpermissions-label-accept-' . $this->requestManager->getAction(),
				'section' => 'handling',
			],
			'submit-decline-reason' => [
				'type' => 'text',
				'label-message' => 'mirahezerequests-label-decline-reason',
				'section' => 'handling',
				'maxlength' => FieldValidator::MAX_TEXT_LENGTH,
				'validation-callback' => $this->isValidDeclineReason( ... ),
			],
			'submit-decline' => [
				'type' => 'submit',
				'flags' => [ 'destructive', 'primary' ],
				'buttonlabel-message' => 'mirahezerequests-label-decline',
				'section' => 'handling',
			],
		];
	}

	/**
	 * @return non-empty-array<string,string>
	 */
	private function getRequestedGroupOptions(): array {
		$options = [];
		foreach ( $this->requestManager->getPermissions() as $group ) {
			$options["group-$group"] = $group;
		}

		return $options;
	}

	private function isValidGroups( ?array $groups, array $alldata ): Message|true {
		if ( isset( $alldata['submit-accept'] ) && !$groups ) {
			return $this->context->msg( 'htmlform-required' );
		}

		return true;
	}

	private function getGroupsInfo(): string {
		$username = $this->requestManager->getUsername();
		$requesterName = $this->requestManager->getRequester()->getName();

		$this->context->getOutput()->addModuleStyles( 'mediawiki.codex.messagebox.styles' );

		$info = $this->getGroupsNotice( $requesterName );
		if ( $username !== $requesterName ) {
			$info .= $this->getGroupsNotice( $username );
		}

		return $info;
	}

	private function getGroupsNotice( string $username ): string {
		$wiki = $this->requestManager->getWiki();
		$language = $this->context->getLanguage();

		$remoteUser = $this->actorStoreFactory->getUserIdentityLookup( $wiki )->getUserIdentityByName( $username );
		$groups = $remoteUser ?
			$this->userGroupManagerFactory->getUserGroupManager( $wiki )->getUserGroups( $remoteUser ) :
			[];

		return Html::noticeBox( $this->context->msg(
			'requestlocalpermissions-info-groups',
			$username,
			$wiki,
			$groups ?
				$language->commaList( array_map( $language->getGroupName( ... ), $groups ) ) :
				$this->context->msg( 'requestlocalpermissions-usergroups-none' )->text()
		)->escaped() );
	}

	private function isHandler(): bool {
		return $this->context->getAuthority()->isAllowed( 'handle-requestlocalpermissions' ) &&
			!$this->context->getUser()->getBlock()?->isSitewide();
	}

	private function canComment(): bool {
		return $this->isHandler() ||
			$this->context->getUser()->equals( $this->requestManager->getRequester() ) ||
			$this->context->getAuthority()->isAllowed( 'comment-requestlocalpermissions' );
	}

	private function getDefaultAcceptReason(): string {
		$link = $this->requestManager->getLink();

		return $this->context->msg(
			$link === null ? 'requestlocalpermissions-reason-default' : 'requestlocalpermissions-reason-default-link',
			(string)$this->requestManager->getId(),
			(string)$link
		)->inContentLanguage()->text();
	}

	private function isValidComment( ?string $comment, array $alldata ): Message|true {
		if ( isset( $alldata['submit-comment'] ) && trim( $comment ?? '' ) === '' ) {
			return $this->context->msg( 'htmlform-required' );
		}

		return FieldValidator::validateLength( $comment, FieldValidator::MAX_TEXT_LENGTH, $this->context );
	}

	private function isValidDeclineReason( ?string $reason, array $alldata ): Message|true {
		if ( isset( $alldata['submit-decline'] ) && trim( $reason ?? '' ) === '' ) {
			return $this->context->msg( 'htmlform-required' );
		}

		return FieldValidator::validateLength( $reason, FieldValidator::MAX_TEXT_LENGTH, $this->context );
	}

	/** @inheritDoc */
	public function getForm( int $requestId ): OOUIHTMLFormTabs {
		$this->requestManager->getById( $requestId );

		$formDescriptor = $this->getFormDescriptor();
		$htmlForm = new OOUIHTMLFormTabs( $formDescriptor, $this->context, 'requestlocalpermissions-section' );

		$htmlForm->setId( 'mirahezerequests-requestlocalpermissions-viewer' );
		$htmlForm->suppressDefaultSubmit();
		$htmlForm->setSubmitCallback( $this->submitForm( ... ) );

		return $htmlForm;
	}

	/**
	 * $form is required to match HTMLForm's submit-callback signature.
	 * @param array $formData
	 * @param HTMLForm $form @phan-unused-param
	 */
	protected function submitForm(
		array $formData,
		HTMLForm $form,
	): bool|Status {
		if ( isset( $formData['submit-comment'] ) ) {
			if ( !$this->canComment() ) {
				return Status::newFatal( 'mirahezerequests-nopermission' );
			}

			$user = $this->context->getUser();
			$comment = trim( $formData['comment'] );

			$this->requestManager->addComment( $comment, $user );
			$this->requestManager->sendNotification( $comment, 'requestlocalpermissions-request-comment', $user );
			$this->redirectToRequest();

			return true;
		}

		if ( !$this->isHandler() ) {
			return Status::newFatal( 'mirahezerequests-nopermission' );
		}

		if ( isset( $formData['submit-accept'] ) ) {
			return $this->accept(
				$formData['submit-accept-groups'],
				trim( $formData['submit-accept-duration'] ?? '' )
			);
		}

		if ( isset( $formData['submit-decline'] ) ) {
			return $this->decline( trim( $formData['submit-decline-reason'] ) );
		}

		return Status::newFatal( 'requestlocalpermissions-error-no-action' );
	}

	private function accept( array $groups, string $duration ): Status|true {
		$authority = $this->context->getAuthority();
		$wiki = $this->requestManager->getWiki();
		$username = $this->requestManager->getUsername();
		$grant = $this->requestManager->getAction() === 'grant';

		$target = $this->actorStoreFactory->getUserIdentityLookup( $wiki )->getUserIdentityByName( $username );
		if ( !$target ) {
			return Status::newFatal( 'requestlocalpermissions-error-nouser', $username, $wiki );
		}

		$changeable = $this->userGroupAssignmentService->getChangeableGroups( $authority, $target );
		$unchangeable = array_diff( $groups, $grant ? $changeable['add'] : $changeable['remove'] );
		if ( $unchangeable ) {
			return Status::newFatal(
				'requestlocalpermissions-error-cannotchange',
				$this->context->getLanguage()->commaList( $unchangeable ),
				count( $unchangeable )
			);
		}

		$timestamp = $duration === '' ? null : UserGroupAssignmentServiceBase::expiryToTimestamp( $duration );
		if ( $timestamp === false || ( $timestamp !== null && $timestamp <= ConvertibleTimestamp::now() ) ) {
			return Status::newFatal( 'requestlocalpermissions-error-duration', $duration );
		}

		$user = $this->context->getUser();
		if ( !$this->requestManager->resolve( MirahezeRequestsStatus::Complete->value, $user ) ) {
			return Status::newFatal( 'mirahezerequests-status-conflict' );
		}

		$completed = false;
		try {
			$this->userGroupAssignmentService->saveChangesToUserGroups(
				$authority,
				$target,
				$grant ? $groups : [],
				$grant ? [] : $groups,
				$grant ? array_fill_keys( $groups, $timestamp ) : [],
				$this->getDefaultAcceptReason()
			);
			$completed = true;
		} finally {
			if ( !$completed ) {
				$this->requestManager->reopen();
			}
		}

		$this->finish(
			'accept',
			$this->context->msg( 'requestlocalpermissions-comment-accepted', implode( ', ', $groups ) ),
			'',
			$groups
		);

		return true;
	}

	private function decline( string $reason ): Status|true {
		if ( !$this->requestManager->resolve( MirahezeRequestsStatus::Declined->value, $this->context->getUser() ) ) {
			return Status::newFatal( 'mirahezerequests-status-conflict' );
		}

		$this->finish(
			'decline',
			$this->context->msg( 'requestlocalpermissions-comment-declined', $reason ),
			$reason,
			$this->requestManager->getPermissions()
		);

		return true;
	}

	private function finish( string $subtype, Message $message, string $reason, array $groups ): void {
		$user = $this->context->getUser();
		$comment = $message->inContentLanguage()->text();

		$this->requestManager->addComment( $comment, $user );
		$this->log( $subtype, $reason, $groups );
		$this->requestManager->sendNotification( $comment, 'requestlocalpermissions-request-status-update', $user );
		$this->redirectToRequest();
	}

	private function log( string $subtype, string $comment, array $groups ): void {
		$logEntry = new ManualLogEntry( 'requestlocalpermissions', $subtype );
		$logEntry->setPerformer( $this->context->getUser() );
		$logEntry->setTarget( $this->getRequestTitle() );
		$logEntry->setComment( $comment );
		$logEntry->setParameters( [
			'4:request-link:requestID' => $this->requestManager->getId(),
			'5::requestTarget' => $this->requestManager->getUsername() . '@' . $this->requestManager->getWiki(),
			'6::permissions' => implode( ', ', $groups ),
		] );
		$logEntry->publish( $logEntry->insert() );
	}

	private function redirectToRequest(): void {
		$this->context->getOutput()->redirect( $this->getRequestTitle()->getFullURL() );
	}

	private function getRequestTitle(): Title {
		return SpecialPage::getTitleFor( 'RequestLocalPermissionsQueue', (string)$this->requestManager->getId() );
	}
}
