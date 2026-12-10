<?php

namespace Violet\VioletConnect\Block\Adminhtml\CreateApiUser;

use Magento\Backend\Block\Widget\Container;
use Magento\Backend\Block\Widget\Context;
use Magento\Integration\Model\IntegrationFactory;
use Magento\Integration\Model\Oauth\TokenFactory;

class Index extends Container
{
    private const INTEGRATION_NAME = 'Violet';

    private IntegrationFactory $integrationFactory;
    private TokenFactory $tokenFactory;
    private ?array $existingIntegration = null;

    public function __construct(
        Context $context,
        IntegrationFactory $integrationFactory,
        TokenFactory $tokenFactory,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->integrationFactory = $integrationFactory;
        $this->tokenFactory = $tokenFactory;
    }

    public function integrationExists(): bool
    {
        return !empty($this->getExistingIntegration());
    }

    public function getToken()
    {
        $existing = $this->getExistingIntegration();
        $token = $this->tokenFactory->create();
        if (!empty($existing['consumer_id'])) {
            $token->loadByConsumerIdAndUserType((int) $existing['consumer_id'], 1);
        }
        return $token;
    }

    public function getAction(): string
    {
        return $this->getUrl('violetconnect/createapiuser/create/index');
    }

    private function getExistingIntegration(): array
    {
        if ($this->existingIntegration === null) {
            $data = $this->integrationFactory->create()
                ->load(self::INTEGRATION_NAME, 'name')
                ->getData();
            $this->existingIntegration = is_array($data) ? $data : [];
        }
        return $this->existingIntegration;
    }
}
