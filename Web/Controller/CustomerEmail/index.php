<?php

namespace Pushwoosh\Web\Controller\CustomerEmail;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Customer\Model\Session;
use Magento\Store\Model\StoreManagerInterface;
use Pushwoosh\Core\Model\UserIdResolver;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    protected $customerSession;

    private $userIdResolver;

    private $storeManager;

    public function __construct(
        Context $context,
        Session $customerSession,
        UserIdResolver $userIdResolver,
        StoreManagerInterface $storeManager
    )
    {
        $this->customerSession = $customerSession;
        $this->userIdResolver = $userIdResolver;
        $this->storeManager = $storeManager;
        parent::__construct($context);
    }

    public function execute()
    {
        $email = null;
        $userId = null;
        $loggedIn = $this->customerSession->isLoggedIn();
        if ($loggedIn) {
            $customer = $this->customerSession->getCustomer();
            $email = $customer->getEmail();
            $userId = $this->userIdResolver->resolve($customer, $this->storeManager->getStore()->getId(), (string)$email);
        }

        // The body names the customer of this session, so no cache layer may keep it for another visitor.
        return $this->resultFactory->create(ResultFactory::TYPE_JSON)
            ->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0, s-maxage=0', true)
            ->setHeader('Pragma', 'no-cache', true)
            ->setHeader('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT', true)
            ->setData(['loggedIn' => $loggedIn, 'email' => $email, 'userId' => $userId]);
    }

    // A read of the caller's own session that changes nothing, so it needs no form key.
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
