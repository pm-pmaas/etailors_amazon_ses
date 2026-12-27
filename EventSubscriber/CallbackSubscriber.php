<?php
/*
 * @copyright       (c) 2024. e-tailors IP B.V. All rights reserved
 * @author          Paul Maas <p.maas@e-tailors.com>
 *
 * @link            https://www.e-tailors.com
 */

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\EventSubscriber;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event\TransportWebhookEvent;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\AmazonSesBundle\Helper\MauticEmailId;
use MauticPlugin\AmazonSesBundle\Helper\SnsWebhookAuthenticator;
use MauticPlugin\AmazonSesBundle\Helper\SnsCertificateUnavailable;
use MauticPlugin\AmazonSesBundle\Mailer\Bulk\DeliveryStore;
use MauticPlugin\AmazonSesBundle\Mailer\Transport\AmazonSesTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class CallbackSubscriber implements EventSubscriberInterface
{
    private TranslatorInterface $translator;
    private SnsWebhookAuthenticator $snsWebhookAuthenticator;
    /**
     * @var LoggerInterface|null
     */
    private $logger;

    public function __construct(
        private TransportCallback $transportCallback,
        private CoreParametersHelper $coreParametersHelper,
        private HttpClientInterface $client,
        private ContactFinder $finder,
        private DncModel $dncModel,
        private LeadModel $leadModel,
        TranslatorInterface|SnsWebhookAuthenticator $translator,
        LoggerInterface|TranslatorInterface|null $logger = null,
        SnsWebhookAuthenticator|LoggerInterface|null $snsWebhookAuthenticator = null,
        private ?DeliveryStore $deliveryStore = null,
    ) {
        if ($translator instanceof SnsWebhookAuthenticator) {
            if (!$logger instanceof TranslatorInterface) {
                throw new \InvalidArgumentException(sprintf(
                    'Expected argument 8 to be an instance of %s when argument 7 is an instance of %s.',
                    TranslatorInterface::class,
                    SnsWebhookAuthenticator::class
                ));
            }

            $this->translator              = $logger;
            $this->logger                  = $snsWebhookAuthenticator instanceof LoggerInterface ? $snsWebhookAuthenticator : null;
            $this->snsWebhookAuthenticator = $translator;

            return;
        }

        $this->translator              = $translator;
        $this->logger                  = $logger instanceof LoggerInterface ? $logger : null;
        $this->snsWebhookAuthenticator = $snsWebhookAuthenticator instanceof SnsWebhookAuthenticator ? $snsWebhookAuthenticator : new SnsWebhookAuthenticator($this->client);
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            EmailEvents::ON_TRANSPORT_WEBHOOK => ['processCallbackRequest', 0],
        ];
    }

    public function processCallbackRequest(TransportWebhookEvent $event): void
    {
        // Mautic stores the DSN with % escaped as %% (see MailerDsnEnvVarProcessor); undo that before parsing
        $dsn = Dsn::fromString(str_replace('%%', '%', (string) $this->coreParametersHelper->get('mailer_dsn')));

        if (AmazonSesTransport::MAUTIC_AMAZONSES_API_SCHEME !== $dsn->getScheme()) {
            return;
        }

        $this->logger->debug('start processCallbackRequest - Amazon SNS Webhook');

        try {
            $snsreq  = $event->getRequest();
            $payload = json_decode($snsreq->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Exception $e) {
            $this->logger->error('SNS: Invalid JSON Payload');
            $event->setResponse(
                $this->createResponse(
                    $this->translator->trans('mautic.amazonses.plugin.sns.callback.json.invalid', [], 'validators'),
                    false
                )
            );

            return;
        }

        if (0 !== json_last_error()) {
            $event->setResponse(
                $this->createResponse(
                    $this->translator->trans('mautic.amazonses.plugin.sns.callback.json.invalid', [], 'validators'),
                    false
                )
            );

            return;
        }

        if (!array_key_exists('Type', $payload)) {
            $event->setResponse(
                $this->createResponse(
                    $this->translator->trans('mautic.amazonses.plugin.sns.callback.json.invalid_payload_type', [], 'validators'),
                    false
                )
            );

            return;
        }

        $type = (string) $payload['Type'];
        try {
            $authenticated = $this->snsWebhookAuthenticator->authenticate($payload, $this->getAllowedSnsTopicArns($dsn));
        } catch (SnsCertificateUnavailable $e) {
            $this->logger?->error('Amazon SNS signing certificate unavailable; notification will be retried.', ['exception' => $e]);
            $event->setResponse(new Response('SNS signing certificate unavailable', Response::HTTP_SERVICE_UNAVAILABLE));

            return;
        }
        if (!$authenticated) {
            $this->logger?->error('Rejected unauthenticated Amazon SNS webhook.', [
                'reason'            => $this->snsWebhookAuthenticator->getLastFailureReason(),
                'type'              => $payload['Type'] ?? null,
                'topic_arn'         => $payload['TopicArn'] ?? null,
                'signing_cert_host' => $this->getUrlHost($payload['SigningCertURL'] ?? null),
            ]);
            $event->setResponse(new Response('Invalid SNS notification', Response::HTTP_FORBIDDEN));

            return;
        }

        $proces_json_res = $this->processJsonPayload($payload, $type);

        if (true == $proces_json_res['hasError']) {
            $eventResponse = $this->createResponse($proces_json_res['message'], false);
        } else {
            $eventResponse = $this->createResponse($proces_json_res['message'], true);
        }

        $this->logger->debug('end processCallbackRequest - Amazon SNS Webhook');
        $event->setResponse($eventResponse);
    }

    /** @return list<string> */
    private function getAllowedSnsTopicArns(Dsn $dsn): array
    {
        $configured = $dsn->getOption('sns_topic_arn')
            ?? $this->coreParametersHelper->get('amazon_ses_sns_topic_arns', []);

        if (is_string($configured)) {
            $configured = preg_split('/[\r\n,]+/', $configured, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if (!is_array($configured)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $topicArn): string => trim((string) $topicArn),
            $configured,
        )));
    }

    private function getUrlHost(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $host : null;
    }

    /**
     * @return Response
     */
    private function createResponse($message, $success)
    {
        if (false == $success) {
            $statusCode = Response::HTTP_BAD_REQUEST;
        } else {
            $statusCode = Response::HTTP_OK;
        }

        return new Response(
            json_encode([
                'message' => $message,
                'success' => $success,
            ]),
            $statusCode,
            ['content-type' => 'application/json']
        );
    }

    /**
     * Process json request from Amazon SES.
     *
     * http://docs.aws.amazon.com/ses/latest/DeveloperGuide/best-practices-bounces-complaints.html
     *
     * @param array<string, mixed> $payload from Amazon SES
     */
    public function processJsonPayload(array $payload, $type): array
    {
        $this->logger?->debug('Start processJsonPayload:');

        $this->deliveryStore?->recordEvent($payload, (string) $type);

        $typeFound = false;
        $hasError  = false;
        $message   = 'PROCESSED';
        switch ($type) {
            case 'SubscriptionConfirmation':
                $typeFound = true;

                $reason = null;

                // Confirm Amazon SNS subscription by calling back the SubscribeURL from the playload
                try {
                    $subscribeUrl = $payload['SubscribeURL'] ?? '';

                    // Validate the SubscribeURL to mitigate SSRF. Only allow HTTPS SNS endpoints on amazonaws.com / amazonaws.com.cn
                    if (!$this->isTrustedAwsSnsUrl($subscribeUrl)) {
                        $reason = 'Untrusted SubscribeURL host';
                        $this->logger?->warning('Rejected SNS SubscribeURL due to untrusted host', ['url' => $subscribeUrl]);
                        break;
                    }

                    $response = $this->client->request('GET', $subscribeUrl);
                    if (200 == $response->getStatusCode()) {
                        $this->logger->info('Callback to SubscribeURL from Amazon SNS successfully');
                        break;
                    } else {
                        $reason = 'HTTP Code '.$response->getStatusCode().', '.$response->getContent();
                    }
                } catch (TransportExceptionInterface $e) {
                    $reason = $e->getMessage();
                }

                if (null !== $reason) {
                    $this->logger->error(
                        'Callback to SubscribeURL from Amazon SNS failed, reason: ',
                        ['reason' => $reason]
                    );

                    $hasError = true;
                    $message  = $this->translator->trans('mautic.amazonses.plugin.sns.callback.subscribe.error', [], 'validators');
                }

                break;

            case 'Notification':
                $typeFound = true;

                try {
                    $message = json_decode($payload['Message'], true, 512, JSON_THROW_ON_ERROR);
                    $innerType = $message['notificationType'] ?? $message['eventType'] ?? 'unknown';
                    $innerResult = $this->processJsonPayload($message, $innerType);
                    $hasError = $innerResult['hasError'];
                    $message = $innerResult['message'];
                } catch (\Exception $e) {
                    $this->logger->error('AmazonCallback: Invalid Notification JSON Payload');
                    $hasError = true;
                    $message  = $this->translator->trans('mautic.amazonses.plugin.sns.callback.notification.json_invalid', [], 'validators');
                }

                break;

            case 'Delivery':
            case 'Send':
            case 'Rendering Failure':
            case 'Reject':
                // Nothing more to do here.
                $typeFound = true;

                break;

            case 'Complaint':
                $typeFound = true;

                $emailId = $this->getEmailHeader($payload);
                $this->logMissingEmailId('complaint', $payload, $emailId);

                // Get bounced recipients in an array
                $complaintRecipients = $payload['complaint']['complainedRecipients'];
                foreach ($complaintRecipients as $complaintRecipient) {
                    // http://docs.aws.amazon.com/ses/latest/DeveloperGuide/notification-contents.html#complaint-object
                    // abuse / auth-failure / fraud / not-spam / other / virus
                    $complianceCode = array_key_exists('complaintFeedbackType', $payload['complaint']) ? $payload['complaint']['complaintFeedbackType'] : 'unknown';
                    $this->transportCallback->addFailureByAddress($this->cleanupEmailAddress($complaintRecipient['emailAddress']), $complianceCode, DoNotContact::UNSUBSCRIBED, $emailId);
                    $this->logger->debug("Mark email '".$complaintRecipient['emailAddress']."' has complained, reason: ".$complianceCode);
                }
                break;

            case 'Bounce':
                $typeFound = true;
                $this->addFailureByAddressCustom($payload);
                break;
            default:
                $typeForLog = $payload['Type']
                    ?? ($payload['eventType'] ?? ($payload['notificationType'] ?? 'unknown'));

                $this->logger?->warning(
                    'SES webhook payload, not processed due to unknown type.',
                    ['Type' => $typeForLog, 'payload' => json_encode($payload)]
                );
                break;
        }

        if (!$typeFound) {
            $message = sprintf(
                $message = $this->translator->trans('mautic.amazonses.plugin.sns.callback.unkown_type', [], 'validators'),
                $type
            );
        }

        $this->logger?->debug('end processJsonPayload:');
        $this->logger?->debug(json_encode($message));

        return [
            'hasError' => $hasError,
            'message'  => $message,
        ];
    }

    private function addFailureByAddressCustom(array $payload): void
    {
        $type = $payload['bounce']['bounceType'];
        $typeName = 'OTHER';
        $channel = 'email';
        if ('Permanent' === $type) {
            $typeName = 'HARD';
        } elseif ('Transient' === $type) {
            $typeName = 'SOFT';
            $channel = 'soft_bounce';
        }
        $emailId = $this->getEmailHeader($payload);
        $this->logMissingEmailId('bounce', $payload, $emailId);
        $bouncedRecipients = $payload['bounce']['bouncedRecipients'];
        foreach ($bouncedRecipients as $bouncedRecipient) {
            $bounceSubType = $payload['bounce']['bounceSubType'];
            $bounceDiagnostic = array_key_exists('diagnosticCode', $bouncedRecipient) ? $bouncedRecipient['diagnosticCode'] : 'unknown';
            $bounceCode = $typeName.': AWS: '.$bounceSubType.': '.$bounceDiagnostic;
            $channelWithId = [$channel => $emailId];
            $this->addFailureByAddress($this->cleanupEmailAddress($bouncedRecipient['emailAddress']),$bounceCode,DoNotContact::BOUNCED,$channelWithId);
            $this->logger->debug("Mark email '" . $bouncedRecipient['emailAddress'] . "' as bounced, reason: " . $bounceCode);
        }
    }

    /**
     * @param string $address
     * @param string $comments
     * @param int    $dncReason
     */
    public function addFailureByAddress($address, $comments, $dncReason = DNC::BOUNCED, $channel = null): void
    {
        $result = $this->finder->findByAddress($address);

        if ($contacts = $result->getContacts()) {
            foreach ($contacts as $contact) {
                $channel = ($channel) ?: 'email';
                if (is_array($channel) && 'soft_bounce' === key($channel)) {
                    $this->addSoftBounceDncEntry($contact, $channel, $dncReason, $comments);
                } else {
                    $this->dncModel->addDncForContact($contact->getId(), $channel, $dncReason, $comments);
                }
            }
        }
    }

    private function addSoftBounceDncEntry(Lead $contact, $channel, int $dncReason, string $comments): void
    {
        $dncEntities       = $contact->getDoNotContact();
        $softBounceUpdated = false;
        foreach ($dncEntities as $dnc) {
            if ('soft_bounce' === $dnc->getChannel()) {
                $this->dncModel->updateDncRecord($dnc, $contact, 'soft_bounce', $dncReason, $comments);
                $this->leadModel->saveEntity($contact);
                $softBounceUpdated = true;
                break;
            }
        }

        if (!$softBounceUpdated) {
            $this->dncModel->addDncForContact($contact->getId(), $channel, $dncReason, $comments);
        }
    }

    /**
     * Validate that the provided URL is a legitimate AWS SNS ConfirmSubscription endpoint.
     *
     * Rules:
     * - Must be HTTPS
     * - Host must match sns(.<region>).amazonaws.com or sns(.<region>).amazonaws.com.cn
     * - Disallow IP literals and localhost/userinfo
     * - Query should include Action=ConfirmSubscription (best‑effort)
     */
    private function isTrustedAwsSnsUrl(string $url): bool
    {
        if ('' === $url) {
            return false;
        }

        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        // Require HTTPS
        if ('https' !== strtolower($parts['scheme'])) {
            return false;
        }

        // No user info allowed
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower($parts['host']);

        // Disallow IPs and localhost
        if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Trusted SNS domains: sns.amazonaws.com, sns.<region>.amazonaws.com, and same with .cn
        $trustedHost = (bool) preg_match('/^sns(\.[a-z0-9-]+)?\.amazonaws\.com(\.cn)?$/', $host);
        if (!$trustedHost) {
            return false;
        }
        // Best-effort: ensure the query indicates ConfirmSubscription
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
            if (isset($query['Action']) && strtolower((string) $query['Action']) === 'confirmsubscription') {
                return true;
            }
        }

        // Some endpoints might use POST forms or different casing; be conservative and require the query param
        return false;
    }

    public function cleanupEmailAddress($email)
    {
        return preg_replace('/(.*)<(.*)>(.*)/s', '\2', $email);
    }

    public function getEmailHeader(array $payload): ?int
    {
        return MauticEmailId::fromSesNotification($payload);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function logMissingEmailId(string $notificationType, array $payload, ?int $emailId): void
    {
        if (null !== $emailId) {
            return;
        }

        $this->logger?->warning(
            'SES {notification_type} notification has no valid Mautic email ID; the contact will be updated, but per-email statistics cannot be attributed.',
            [
                'notification_type' => $notificationType,
                'ses_message_id'    => $payload['mail']['messageId'] ?? null,
            ]
        );
    }
}
