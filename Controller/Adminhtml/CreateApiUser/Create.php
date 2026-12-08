<?php

namespace Violet\VioletConnect\Controller\Adminhtml\CreateApiUser;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Oauth\Helper\Oauth as OauthHelper;
use Magento\Integration\Model\AuthorizationService;
use Magento\Integration\Model\IntegrationFactory;
use Magento\Integration\Model\OauthService;
use Magento\Integration\Model\Oauth\TokenFactory;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Violet API User Creation
 *
 * Creates and authorizes a Violet REST API user, then returns the
 * generated credentials to the admin UI.
 */
class Create extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Violet_VioletConnect::createapiuser';

    private const INTEGRATION_NAME = 'Violet';
    private const INTEGRATION_EMAIL = 'integrations@violet.io';

    private ScopeConfigInterface $scopeConfig;
    private JsonFactory $jsonFactory;
    private IntegrationFactory $integrationFactory;
    private OauthService $oauthService;
    private AuthorizationService $authorizationService;
    private TokenFactory $tokenFactory;
    private OauthHelper $oauthHelper;
    private LoggerInterface $logger;

    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig,
        JsonFactory $jsonFactory,
        IntegrationFactory $integrationFactory,
        OauthService $oauthService,
        AuthorizationService $authorizationService,
        TokenFactory $tokenFactory,
        OauthHelper $oauthHelper,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->scopeConfig = $scopeConfig;
        $this->jsonFactory = $jsonFactory;
        $this->integrationFactory = $integrationFactory;
        $this->oauthService = $oauthService;
        $this->authorizationService = $authorizationService;
        $this->tokenFactory = $tokenFactory;
        $this->oauthHelper = $oauthHelper;
        $this->logger = $logger;
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();
        try {
            $this->createOrRotateIntegration();
            return $result->setData(['success' => true]);
        } catch (\Exception $e) {
            $this->logger->critical('Violet: failed to create/rotate integration', ['exception' => $e]);
            return $result->setHttpResponseCode(500)
                ->setData(['success' => false, 'message' => __('Unable to create Violet integration.')]);
        }
    }

    private function createOrRotateIntegration(): void
    {
        $existingIntegration = $this->integrationFactory->create()
            ->load(self::INTEGRATION_NAME, 'name')
            ->getData();

        if (empty($existingIntegration)) {
            $this->createIntegration();
            return;
        }

        $this->rotateToken((int) $existingIntegration['consumer_id']);
    }

    private function createIntegration(): void
    {
        $integration = $this->integrationFactory->create()->setData([
            'name' => self::INTEGRATION_NAME,
            'email' => self::INTEGRATION_EMAIL,
            'status' => '1',
            'endpoint' => $this->getVioletApiPath(),
            'setup_type' => '0',
        ]);
        $integration->save();
        $integrationId = (int) $integration->getId();

        $consumer = $this->oauthService->createConsumer(['name' => 'Integration' . $integrationId]);
        $integration->setConsumerId($consumer->getId());
        $integration->save();

        $this->authorizationService->grantAllPermissions($integrationId);

        $token = $this->tokenFactory->create();
        $token->createVerifierToken((int) $consumer->getId());
        $token->setType('access');
        $token->save();
    }

    private function rotateToken(int $consumerId): void
    {
        $token = $this->tokenFactory->create();
        $token->loadByConsumerIdAndUserType($consumerId, 1);

        if (!empty($token->getData())) {
            $token->setToken($this->oauthHelper->generateToken());
            $token->setSecret($this->oauthHelper->generateTokenSecret());
            $token->setVerifier($this->oauthHelper->generateVerifier());
            $token->save();
            return;
        }

        $token = $this->tokenFactory->create();
        $token->createVerifierToken($consumerId);
        $token->setType('access');
        $token->save();
    }

    private function getVioletApiPath(): string
    {
        $pathOverride = $this->scopeConfig->getValue('violet/env/violet_apipath', ScopeInterface::SCOPE_STORE);
        if (is_string($pathOverride) && $pathOverride !== ''
            && \Violet\VioletConnect\Model\Config\Backend\ApiPath::isAllowed($pathOverride)
        ) {
            // endpoints are appended to it, so make sure it ends with a slash
            return rtrim($pathOverride, '/') . '/';
        }

        $testMode = $this->scopeConfig->getValue('violet/env/violet_testmode', ScopeInterface::SCOPE_STORE);
        return $testMode !== '0' ? 'https://sandbox-api.violet.io/v1/' : 'https://api.violet.io/v1/';
    }
}
