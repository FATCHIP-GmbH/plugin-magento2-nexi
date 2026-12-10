<?php

namespace Fatchip\Nexi\Controller\Onepage;

use Fatchip\Nexi\Model\Method\BaseMethod;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;

class Failure extends \Magento\Framework\App\Action\Action implements CsrfAwareActionInterface
{
    /**
     * Checkout session
     *
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * Order factory
     *
     * @var \Magento\Sales\Model\OrderFactory
     */
    protected $orderFactory;

    /**
     * Url builder object
     *
     * @var \Magento\Framework\Url
     */
    protected $urlBuilder;

    /**
     * @var \Fatchip\Nexi\Helper\Encryption
     */
    protected $encryptionHelper;

    /**
     * @var \Fatchip\Nexi\Model\ResourceModel\ApiLog
     */
    protected $apiLog;

    /**
     * @var \Fatchip\Nexi\Helper\Api
     */
    protected $apiHelper;

    /**
     * Constructor
     *
     * @param \Magento\Framework\App\Action\Context           $context
     * @param \Magento\Checkout\Model\Session                 $checkoutSession
     * @param \Magento\Sales\Model\OrderFactory               $orderFactory
     * @param \Magento\Framework\Url                          $urlBuilder
     * @param \Fatchip\Nexi\Helper\Encryption             $encryptionHelper
     * @param \Fatchip\Nexi\Model\ResourceModel\ApiLog    $apiLog
     * @param \Fatchip\Nexi\Helper\Api                    $apiHelper
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Magento\Framework\Url $urlBuilder,
        \Fatchip\Nexi\Helper\Encryption $encryptionHelper,
        \Fatchip\Nexi\Model\ResourceModel\ApiLog $apiLog,
        \Fatchip\Nexi\Helper\Api $apiHelper
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->orderFactory = $orderFactory;
        $this->urlBuilder = $urlBuilder;
        $this->encryptionHelper = $encryptionHelper;
        $this->apiLog = $apiLog;
        $this->apiHelper = $apiHelper;
    }

    /**
     * @inheritdoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    protected function clearSessionParams()
    {
        $this->checkoutSession->unsComputopTmpRefnr();
        $this->checkoutSession->unsComputopQuoteComparisonString();
        $this->checkoutSession->unsComputopRedirectNoOrder();
        $this->checkoutSession->unsComputopEasyCreditDob();
    }

    /**
     * @return string
     */
    protected function getRedirectUrl()
    {
        return $this->urlBuilder->getUrl('checkout/cart');
    }

    /**
     * @param $order
     * @return void
     */
    protected function handleOrder($order)
    {
        // hook to add custom order handling
    }

    /**
     * Checks if the order may be canceled
     * A response with MAC has to be valid, has to belong to the order and must not have a success status,
     * without MAC (e.g. back link) the customer has to be redirected to Computop in this session before
     * and the url has to contain the token of this session
     *
     * @param  \Magento\Sales\Model\Order $order
     * @param  array|false                $response
     * @return bool
     */
    protected function isCancelAllowed($order, $response)
    {
        if (!empty($response['MAC'])) {
            if ($this->encryptionHelper->isResponseMacValid($response) === false || $this->apiHelper->isSuccessStatus($response) === true) {
                return false;
            }
            // computop_transid is set before the redirect, last_trans_id is used in creditcard silent mode
            return in_array($response['TransID'] ?? '', [$order->getComputopTransid(), $order->getPayment()->getLastTransId()], true);
        }
        $token = (string)$this->checkoutSession->getComputopReturnToken();
        if (empty($this->checkoutSession->getComputopCustomerIsRedirected()) || $token === '') {
            return false;
        }
        return hash_equals($token, (string)$this->getRequest()->getParam('ct'));
    }

    /**
     * @return mixed
     */
    public function execute()
    {
        try {
            $response = false;
            if (!empty($this->getRequest()->getParam('Data')) && $this->getRequest()->getParam('Len')) {
                $response = $this->encryptionHelper->decrypt($this->getRequest()->getParam('Data'), $this->getRequest()->getParam('Len'));
                $this->apiLog->addApiLogResponse($response);
            }

            if ($this->getRequest()->getParam('error')) {
                $this->checkoutSession->setComputopIsError(true);
            }

            if (empty($this->checkoutSession->getComputopTmpRefnr())) { // no order created pre-redirect, therefor no order to cancel
                $orderId = $this->checkoutSession->getLastOrderId();
                $order = $orderId ? $this->orderFactory->create()->load($orderId) : false;
                if ($order) {
                    $this->handleOrder($order);

                    $methodInstance = $order->getPayment()->getMethodInstance();
                    if ($methodInstance instanceof BaseMethod && $methodInstance->isCancelationNeededOnFailure() === true && $this->isCancelAllowed($order, $response) === true) {
                        $order->cancel()->save();
                        $this->checkoutSession->restoreQuote();
                        $this->checkoutSession
                            ->unsLastQuoteId()
                            ->unsLastSuccessQuoteId()
                            ->unsLastOrderId();
                    }
                }
            }

            $this->clearSessionParams();
        } catch (LocalizedException $e) {
            $this->messageManager->addExceptionMessage($e, $e->getMessage());
        } catch (\Exception $e) {
            $this->messageManager->addExceptionMessage($e, __('Error while canceling the payment'));
        }

        if (!empty($response['Description']) && $this->encryptionHelper->isResponseMacValid($response) === true) {
            $this->messageManager->addErrorMessage('An error occured during the Checkout: '.$response['Description']);
        }

        /** @var \Magento\Framework\Controller\Result\Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        return $resultRedirect->setUrl($this->getRedirectUrl());
    }
}
