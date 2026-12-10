<?php

namespace Violet\VioletConnect\Controller\Adminhtml\CreateApiUser;

class Index extends \Magento\Backend\App\Action
{
    public const ADMIN_RESOURCE = 'Violet_VioletConnect::createapiuser';

    public function execute()
    {
        $this->_view->loadLayout();
        $this->_view->getLayout()->initMessages();
        $this->_view->renderLayout();
    }
}
