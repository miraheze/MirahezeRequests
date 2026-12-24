<?php

declare( strict_types = 1 );

namespace Miraheze\MirahezeRequests\Specials\Viewer;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Linker\Linker;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Status\StatusFormatter;
use MediaWiki\Title\Title;
use Miraheze\MirahezeRequests\FieldValidator;
use Miraheze\MirahezeRequests\MirahezeRequestsStatus;
use Miraheze\MirahezeRequests\OOUIHTMLFormTabs;
use Miraheze\MirahezeRequests\Requests\AccountCreator;
use Miraheze\MirahezeRequests\Requests\AccountRequestMailer;
use Miraheze\MirahezeRequests\Requests\RequestAccountManager;
use Miraheze\MirahezeRequests\Requests\UsernameValidator;
use Miraheze\MirahezeRequests\Services\IpCodenameGenerator;
use Miraheze\MirahezeRequests\Services\MirahezeRequestsDatabaseService;
use Miraheze\MirahezeRequests\Specials\AccountRequestRouter;
use StatusValue;
use Wikimedia\Message\MessageSpecifier;

class RequestAccountViewer extends RequestViewer {

	private const int SAME_EMAIL_LIMIT = 10;

	public function __construct(
		private readonly IContextSource $context,
		private readonly LinkRenderer $linkRenderer,
		private readonly AuthManager $authManager,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly StatusFormatter $statusFormatter,
		private readonly AccountCreator $accountCreator,
		private readonly AccountRequestMailer $requestMailer,
		private readonly RequestAccountManager $requestManager,
		private readonly MirahezeRequestsDatabaseService $dbService,
		private readonly AccountRequestRouter $accountRequestRouter,
		private readonly IpCodenameGenerator $codenameGenerator,
	) {
	}

	/** @inheritDoc */
	public function getFormDescriptor(): array {
		if ( !$this->requestManager->isInQueue() ) {
			$this->context->getOutput()->addHTML(
				Html::errorBox( $this->context->msg( 'mirahezerequests-notfound' )->escaped() )
			);
			return [];
		}

		// Handlers can view and handle any request, including their own.
		// Other requesters can view their own read-only - otherwise the
		// "request filed" success link 403s.
		$isHandler = $this->isHandler();
		$requester = $this->requestManager->getRequester();
		$isOwner = $requester && $this->context->getUser()->equals( $requester );

		if ( !$isHandler && !$isOwner ) {
			$this->context->getOutput()->addHTML(
				Html::errorBox( $this->context->msg( 'mirahezerequests-nopermission' )->escaped() )
			);
			return [];
		}

		$formDescriptor = [
			'username' => [
				'label-message' => 'requestaccount-username',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->requestManager->getUsername(),
			],
			'email' => [
				'label-message' => 'requestaccount-email',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->requestManager->getEmail(),
			],
		];

		// other requests are none of the requester's business
		if ( $isHandler ) {
			$formDescriptor['same-email'] = [
				'label-message' => 'requestaccount-label-same-email',
				'type' => 'info',
				'section' => 'details',
				'default' => $this->formatRequestsWithSameEmail(),
				'raw' => true,
			];
		}

		if ( $requester ) {
			$formDescriptor['requester'] = [
				'label-message' => 'mirahezerequests-label-requester',
				'type' => 'info',
				'section' => 'details',
				'default' => htmlspecialchars( $requester->getName() ) .
					Linker::userToolLinks( $requester->getId(), $requester->getName() ),
				'raw' => true,
			];
		} else {
			$formDescriptor['requester'] = [
				'label-message' => 'mirahezerequests-label-requester',
				'type' => 'info',
				'section' => 'details',
				'default' => $this->codenameGenerator->generate( $this->requestManager->getIp() )
					?? $this->context->msg( 'mirahezerequests-requester-anonymous' )->text(),
			];
		}

		$formDescriptor += [
			'requestedDate' => [
				'label-message' => 'mirahezerequests-label-requested-date',
				'type' => 'info',
				'section' => 'details',
				'default' => $this->context->getLanguage()->userTimeAndDate(
					$this->requestManager->getTimestamp(), $this->context->getUser()
				),
			],
			'reason' => [
				'label-message' => 'requestaccount-reason',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->context->msg(
					'requestaccount-' . $this->requestManager->getReason() . '-label'
				)->text(),
			],
		];

		$globalBlockReason = $this->requestManager->getGlobalBlockReason();
		if ( $globalBlockReason !== null ) {
			$formDescriptor['globalblock-reason'] = [
				'label-message' => 'requestaccount-globalblock-reason',
				'type' => 'text',
				'readonly' => true,
				'section' => 'details',
				'default' => $this->context->msg( "requestaccount-globalblock-reason-$globalBlockReason" )->text(),
			];
		}

		$formDescriptor += [
			'explanation' => [
				'type' => 'textarea',
				'rows' => 6,
				'readonly' => true,
				'label-message' => 'requestaccount-explanation',
				'default' => $this->requestManager->getExplanation(),
				'section' => 'details',
			],
			'comments' => [
				'type' => 'textarea',
				'rows' => 4,
				'readonly' => true,
				'label-message' => 'requestaccount-comments',
				'default' => $this->requestManager->getComments(),
				'section' => 'details',
			],
		];

		$canSeeIp = $isHandler && $this->requestManager->canSeeIp( $this->context->getUser() );
		if ( $canSeeIp ) {
			$formDescriptor['ip'] = [
				'label-message' => 'mirahezerequests-label-ip',
				'type' => 'info',
				'section' => 'details',
				'default' => $this->formatIp(),
				'raw' => true,
			];
		}

		$canRetryMail = $this->canRetryApprovalMail();
		if ( $this->requestManager->isFinalized() || $canRetryMail ) {
			$formDescriptor['resolved-info'] = [
				'type' => 'info',
				'default' => $this->buildResolvedInfoHtml(),
				'raw' => true,
				'section' => 'details',
			];

			if ( $canRetryMail && $isHandler ) {
				$formDescriptor['submit-resend'] = [
					'type' => 'submit',
					'buttonlabel-message' => 'requestaccount-resend',
					'section' => 'handling',
				];
			}
			return $formDescriptor;
		}

		$formDescriptor['status'] = [
			'label-message' => 'mirahezerequests-label-status',
			'type' => 'text',
			'readonly' => true,
			'section' => 'details',
			'default' => $this->context->msg(
				'mirahezerequests-status-' . $this->requestManager->getStatus()
			)->text(),
		];

		return $isHandler ? $formDescriptor + $this->getHandlingDescriptor( $canSeeIp ) : $formDescriptor;
	}

	private function isHandler(): bool {
		return $this->context->getAuthority()->isAllowed( 'handle-requestaccount' ) &&
			!$this->context->getUser()->getBlock()?->isSitewide();
	}

	private function canRetryApprovalMail(): bool {
		return $this->requestManager->getStatus() === MirahezeRequestsStatus::MailFailed->value;
	}

	private function getHandlingDescriptor( bool $canSeeIp ): array {
		$authority = $this->context->getAuthority();

		// The block details contain the target IP or range, so they follow
		// the same visibility rule as the IP address itself.
		$info = '';
		$blocks = $this->requestManager->getIpBlocks();
		if ( $blocks ) {
			$info .= $canSeeIp ?
				Html::noticeBox( htmlspecialchars( implode( "\n", $blocks ) ) ) :
				Html::warningBox(
					$this->context->msg( 'requestaccount-warning-ip-blocked' )->parse()
				);
		}

		$nameWarnings = $this->requestManager->getNameWarnings();
		foreach ( $nameWarnings as $nameWarning ) {
			$warningHtml = is_string( $nameWarning )
				? htmlspecialchars( $nameWarning )
				: $this->context->msg( $nameWarning )->parse();
			$info .= Html::warningBox(
				$this->context->msg( 'requestaccount-warning-name-check' )->parse() . $warningHtml
			);
		}

		$creatable = $this->authManager->canCreateAccount( $this->requestManager->getUsername() );
		// checked as the handler, so overridable checks pass here
		if (
			!$creatable->isGood() &&
			(
				UsernameValidator::getOverrideRight( $creatable ) === null ||
				!$nameWarnings
			)
		) {
			$info .= Html::warningBox(
				$this->context->msg( 'requestaccount-warning-not-creatable' )
					->plaintextParams( $this->requestManager->getUsername() )
					->params( $this->statusFormatter->getMessage( $creatable ) )
					->parse()
			);
		}

		$descriptor = [
			'handle-info' => [
				'type' => 'info',
				'default' => $info,
				'raw' => true,
				'section' => 'handling',
			],
		];

		// offered to anyone with the right, as the need can't be told here
		if (
			$this->extensionRegistry->isLoaded( 'TitleBlacklist' ) &&
			$authority->isAllowedAny( 'tboverride', 'tboverride-account' )
		) {
			$descriptor['ignore-titleblacklist'] = [
				'type' => 'check',
				'label-message' => 'titleblacklist-override',
				'section' => 'handling',
			];
		}

		if (
			$this->extensionRegistry->isLoaded( 'AntiSpoof' ) &&
			$authority->isAllowed( 'override-antispoof' )
		) {
			$descriptor['ignore-antispoof'] = [
				'type' => 'check',
				'label-message' => 'antispoof-ignore',
				'section' => 'handling',
			];
		}

		return $descriptor + [
			'submit-accept' => [
				'type' => 'submit',
				'buttonlabel-message' => 'mirahezerequests-label-accept',
				'disabled' => $this->requestManager->userExists(),
				'section' => 'handling',
			],
			'submit-decline' => [
				'type' => 'submit',
				'flags' => [ 'destructive', 'primary' ],
				'buttonlabel-message' => 'mirahezerequests-label-decline',
				'section' => 'handling',
			],
			'submit-decline-reason' => [
				'type' => 'text',
				'label-message' => 'mirahezerequests-label-decline-reason',
				'section' => 'handling',
				'maxlength' => FieldValidator::MAX_TEXT_LENGTH,
				'validation-callback' => $this->isValidDeclineReason( ... ),
			],
		];
	}

	private function isValidDeclineReason( ?string $reason, array $alldata ): Message|true {
		if ( isset( $alldata['submit-decline'] ) && ( !$reason || ctype_space( $reason ) ) ) {
			return $this->context->msg( 'htmlform-required' );
		}

		return FieldValidator::validateLength( $reason, FieldValidator::MAX_TEXT_LENGTH, $this->context );
	}

	private function buildResolvedInfoHtml(): string {
		$rows = [
			'mirahezerequests-label-status' => htmlspecialchars( $this->context->msg(
				'mirahezerequests-status-' . $this->requestManager->getStatus()
			)->text() ),
		];

		$completedTimestamp = $this->requestManager->getCompletedTimestamp();
		if ( $completedTimestamp ) {
			$rows['mirahezerequests-label-completed-date'] = htmlspecialchars(
				$this->context->getLanguage()->userTimeAndDate( $completedTimestamp, $this->context->getUser() )
			);
		}

		$completedUser = $this->requestManager->getCompletedUser();
		if ( $completedUser ) {
			$rows['mirahezerequests-label-donetby'] = htmlspecialchars( $completedUser->getName() ) .
				Linker::userToolLinks( $completedUser->getId(), $completedUser->getName() );
		}

		$notes = $this->requestManager->getNotes();
		if ( $notes !== '' ) {
			$rows['mirahezerequests-label-reason'] = nl2br( htmlspecialchars( $notes ) );
		}

		$html = Html::openElement( 'dl', [ 'class' => 'mirahezerequests-resolved-info' ] );
		foreach ( $rows as $labelKey => $valueHtml ) {
			$html .= Html::element( 'dt',
				[ 'style' => 'font-weight:bold;margin-top:0.5em;' ],
				$this->context->msg( $labelKey )->text()
			);
			$html .= Html::rawElement( 'dd', [ 'style' => 'margin-left:1.5em;' ], $valueHtml );
		}
		$html .= Html::closeElement( 'dl' );

		return $html;
	}

	private function formatRequestsWithSameEmail(): string {
		// one more to know whether to link the full list
		$others = $this->requestManager->getOtherRequestsWithSameEmail( self::SAME_EMAIL_LIMIT + 1 );
		if ( !$others ) {
			return $this->context->msg( 'requestaccount-same-email-none' )->escaped();
		}

		$items = [];
		foreach ( array_slice( $others, 0, self::SAME_EMAIL_LIMIT ) as $other ) {
			$items[] = $this->linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'RequestAccountQueue', (string)$other['id'] ),
				"#{$other['id']}"
			) . ' ' . $this->context->msg( 'parentheses' )
				->params( $this->context->msg( "mirahezerequests-status-{$other['status']}" )->text() )
				->escaped();
		}

		$html = $this->context->getLanguage()->commaList( $items );

		if ( count( $others ) > self::SAME_EMAIL_LIMIT ) {
			$html .= ' ' . $this->linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'RequestAccountQueue' ),
				$this->context->msg( 'requestaccount-same-email-all' )->text(),
				[],
				[ 'emailRequestId' => $this->requestManager->getId(), 'status' => '*', 'type' => 'all' ]
			);
		}

		return $html;
	}

	private function formatIp(): string {
		$ip = $this->requestManager->getIp();
		if ( $ip === '' ) {
			return $this->context->msg( 'requestaccount-ip-purged' )->escaped();
		}

		$authority = $this->context->getAuthority();
		$links = [
			$this->linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'Contributions', $ip ),
				$this->context->msg( 'contribslink' )->text()
			),
		];

		// only actions the viewer can perform, like Special:Contributions
		if ( $authority->isAllowed( 'block' ) ) {
			$links[] = $this->linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'Block', $ip ),
				$this->context->msg( 'requestaccount-iplink-block' )->text()
			);
		}

		$links[] = $this->linkRenderer->makeKnownLink(
			SpecialPage::getTitleFor( 'BlockList' ),
			$this->context->msg( 'requestaccount-iplink-blocklist' )->text(),
			[],
			[ 'wpTarget' => $ip ]
		);
		$links[] = $this->linkRenderer->makeKnownLink(
			SpecialPage::getTitleFor( 'Log', 'block' ),
			$this->context->msg( 'requestaccount-iplink-blocklog' )->text(),
			[],
			[ 'page' => "User:$ip" ]
		);

		if ( $this->extensionRegistry->isLoaded( 'GlobalBlocking' ) ) {
			if ( $authority->isAllowed( 'globalblock' ) ) {
				$links[] = $this->linkRenderer->makeKnownLink(
					SpecialPage::getTitleFor( 'GlobalBlock', $ip ),
					$this->context->msg( 'requestaccount-iplink-globalblock' )->text()
				);
			}

			$links[] = $this->linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'GlobalBlockList', $ip ),
				$this->context->msg( 'requestaccount-iplink-globalblocklist' )->text()
			);
		}

		return htmlspecialchars( $ip ) . ' ' . $this->context->msg( 'parentheses' )
			->rawParams( $this->context->getLanguage()->pipeList( $links ) )
			->escaped();
	}

	/** @inheritDoc */
	public function getForm( int $requestId ): OOUIHTMLFormTabs {
		// The handling section contains Codex message boxes.
		$this->context->getOutput()->addModuleStyles( 'mediawiki.codex.messagebox.styles' );
		$this->requestManager->getById( $requestId );

		$formDescriptor = $this->getFormDescriptor();
		$htmlForm = new OOUIHTMLFormTabs( $formDescriptor, $this->context, 'requestaccount-section' );

		$htmlForm->setId( 'mirahezerequests-requestaccount-viewer' );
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
		// Non-handlers get no buttons, but could still post
		if ( !$this->isHandler() ) {
			return Status::newFatal( 'mirahezerequests-nopermission' );
		}

		if ( isset( $formData['submit-resend'] ) ) {
			return $this->retryApprovalMail();
		}

		if ( $this->requestManager->isFinalized() ) {
			return Status::newFatal( 'mirahezerequests-status-conflict' );
		}

		if ( isset( $formData['submit-accept'] ) ) {
			return $this->accept( $formData );
		}

		if ( isset( $formData['submit-decline'] ) ) {
			return $this->decline( $formData );
		}

		return Status::newFatal( 'requestaccount-error-no-action' );
	}

	private function accept( array $formData ): bool|Status {
		$user = $this->context->getUser();

		// claim first so no other handler acts meanwhile
		if ( !$this->requestManager->transitionStatus(
			MirahezeRequestsStatus::Pending->value, MirahezeRequestsStatus::Starting->value
		) ) {
			return Status::newFatal( 'mirahezerequests-status-conflict' );
		}

		$completed = false;
		try {
			$status = $this->accountCreator->createAccount(
				$this->requestManager->getId(),
				$this->requestManager->getUsername(),
				$this->requestManager->getEmail(),
				$user,
				ignoreTitleBlacklist: !empty( $formData['ignore-titleblacklist'] ),
				ignoreAntiSpoof: !empty( $formData['ignore-antispoof'] ),
				webRequest: $this->context->getRequest(),
				messageLocalizer: $this->context,
			);
			if ( !$status->isGood() ) {
				return $status;
			}

			$notes = $this->context->msg( 'requestaccount-notes-created' )->inContentLanguage()->text();
			$this->requestManager->resolve( MirahezeRequestsStatus::Sending->value, $user, $notes );
			$completed = true;
			$this->log( 'accept', '' );

			// Setting the confirmed email can invalidate the password from account creation.
			$status = $this->accountCreator->reissueTemporaryPassword(
				$this->requestManager->getUsername(), $this->requestManager->getEmail(), $user
			);
			if ( !$status->isGood() ) {
				$this->requestManager->finishApprovalMail( false, $this->getApprovalMailFailureNotes( $status ) );
				return $status;
			}

			$this->queueApprovalMail( $status->getValue() );
			$this->redirectToQueue();

			return true;
		} finally {
			// don't leave the request claimed if creation failed or threw
			if ( !$completed ) {
				$this->requestManager->transitionStatus(
					MirahezeRequestsStatus::Starting->value, MirahezeRequestsStatus::Pending->value
				);
			}
		}
	}

	private function retryApprovalMail(): bool|Status {
		if ( !$this->canRetryApprovalMail() || !$this->requestManager->transitionStatus(
			MirahezeRequestsStatus::MailFailed->value, MirahezeRequestsStatus::Sending->value
		) ) {
			return Status::newFatal( 'mirahezerequests-status-conflict' );
		}

		$queued = false;
		try {
			$status = $this->accountCreator->reissueTemporaryPassword(
				$this->requestManager->getUsername(),
				$this->requestManager->getEmail(),
				$this->context->getUser()
			);
			if ( !$status->isGood() ) {
				return $status;
			}

			$this->log( 'resend', '' );
			$this->queueApprovalMail( $status->getValue() );
			$queued = true;
			$this->redirectToQueue();
			return true;
		} finally {
			if ( !$queued ) {
				$this->requestManager->transitionStatus(
					MirahezeRequestsStatus::Sending->value, MirahezeRequestsStatus::MailFailed->value
				);
			}
		}
	}

	private function queueApprovalMail( string $temporaryPassword ): void {
		// The shared manager may load another request before the callback runs.
		$request = clone $this->requestManager;
		$this->dbService->getDbw()->onTransactionCommitOrIdle(
			function () use ( $request, $temporaryPassword ): void {
				$success = false;
				$notes = $this->context->msg( 'requestaccount-notes-mail-interrupted' )->inContentLanguage()->text();
				try {
					$mailStatus = $this->requestMailer->sendApproved( $request, $temporaryPassword, $this->context );
					$success = $mailStatus->isGood();
					$notes = $success ?
						$this->context->msg( 'requestaccount-notes-created' )->inContentLanguage()->text() :
						$this->getApprovalMailFailureNotes( $mailStatus );
				} catch ( \Throwable $e ) {
					LoggerFactory::getInstance( 'MirahezeRequests' )->error(
						'Account notification failed for request {requestId}',
						[ 'requestId' => $request->getId(), 'exception' => $e ]
					);
				} finally {
					$request->finishApprovalMail( $success, $notes );
				}
			},
			__METHOD__
		);
	}

	private function getApprovalMailFailureNotes( StatusValue $status ): string {
		$errors = array_map(
			static fn ( MessageSpecifier $message ): string => Message::newFromSpecifier( $message )
				->inContentLanguage()->plain(),
			$status->getMessages()
		);
		return $this->context->msg( 'requestaccount-notes-created-mail-failed' )
			->params( implode( "\n", $errors ) )
			->inContentLanguage()->plain();
	}

	private function decline( array $formData ): bool|Status {
		if ( !$this->requestManager->transitionStatus(
			MirahezeRequestsStatus::Pending->value, MirahezeRequestsStatus::Declined->value
		) ) {
			return Status::newFatal( 'mirahezerequests-status-conflict' );
		}

		$reason = trim( $formData['submit-decline-reason'] ?? '' );
		$this->requestManager->resolve( MirahezeRequestsStatus::Declined->value, $this->context->getUser(), $reason );
		$this->log( 'decline', $reason );

		if ( !$this->requestMailer->sendDeclined( $this->requestManager, $reason, $this->context )->isGood() ) {
			$this->context->getOutput()->addHTML(
				Html::warningBox( $this->context->msg( 'requestaccount-decline-mail-failed' )->parse() )
			);
			return true;
		}

		$this->redirectToQueue();
		return true;
	}

	private function log( string $subtype, string $comment ): void {
		$logEntry = new ManualLogEntry( 'requestaccount', $subtype );
		$logEntry->setPerformer( $this->context->getUser() );
		$logEntry->setTarget( $this->getRequestTitle() );
		$logEntry->setComment( $comment );
		$logEntry->setParameters( [ '4::requestTarget' => $this->requestManager->getUsername() ] );
		$logEntry->publish( $logEntry->insert() );
	}

	private function redirectToQueue(): void {
		// so reloading doesn't resubmit
		$this->context->getOutput()->redirect(
			$this->accountRequestRouter->getQueueURL( [] )
		);
	}

	private function getRequestTitle(): Title {
		return SpecialPage::getTitleFor( 'RequestAccountQueue', (string)$this->requestManager->getId() );
	}
}
