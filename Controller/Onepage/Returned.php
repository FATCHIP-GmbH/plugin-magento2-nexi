<?php

namespace Fatchip\Nexi\Controller\Onepage;

use Fatchip\Nexi\Model\Method\RedirectNoOrder;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Sales\Model\Order;

class Returned extends \Magento\Framework\App\Action\Action implements CsrfAwareActionInterface
{
    /**
     * Checkout session
     *
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    /**
     * @var \Fatchip\Nexi\Model\ResourceModel\ApiLog
     */
    protected $apiLog;

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    protected $quoteRepository;

    /**
     * @var \Fatchip\Nexi\Helper\Encryption
     */
    protected $encryptionHelper;

    /**
     * @var \Fatchip\Nexi\Model\Api\Request\Inquire
     */
    protected $inquireRequest;

    /**
     * Constructor
     *
     * @param \Magento\Framework\App\Action\Context           $context
     * @param \Magento\Checkout\Model\Session                 $checkoutSession
     * @param \Fatchip\Nexi\Model\ResourceModel\ApiLog        $apiLog
     * @param \Fatchip\Nexi\Helper\Encryption                 $encryptionHelper
     * @param \Magento\Quote\Api\CartRepositoryInterface      $quoteRepository
     * @param \Fatchip\Nexi\Model\Api\Request\Inquire         $inquireRequest
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Fatchip\Nexi\Model\ResourceModel\ApiLog $apiLog,
        \Fatchip\Nexi\Helper\Encryption $encryptionHelper,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Fatchip\Nexi\Model\Api\Request\Inquire $inquireRequest
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->apiLog = $apiLog;
        $this->encryptionHelper = $encryptionHelper;
        $this->quoteRepository = $quoteRepository;
        $this->inquireRequest = $inquireRequest;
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

    /**
     * @param string $errorMessage
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\ResultInterface
     */
    protected function redirectToCart($errorMessage = null)
    {
        $this->messageManager->addErrorMessage('An error occured during the Checkout'.(empty($errorMessage) ? '.' : ': '.$errorMessage));
        return $this->_redirect($this->_url->getUrl('checkout/cart'));
    }

    /**
     * @return mixed
     */
    protected function getPayment()
    {
        $isNoOrderRedirect = $this->checkoutSession->getComputopRedirectNoOrder();

        $order = $this->checkoutSession->getLastRealOrder();
        if ($order->getId() && empty($isNoOrderRedirect)) {
            $payment = $order->getPayment();
        } else {
            $quote = $this->checkoutSession->getQuote();
            $payment = $quote->getPayment();
        }
        $this->checkoutSession->unsComputopRedirectNoOrder();
        return $payment;
    }

    /**
     * Checks the MAC of the response
     * Some payment methods (e.g. Amazon Pay) don't send a MAC to URLSuccess, in that case the payment status is requested from Computop
     *
     * @param  array $response
     * @return bool
     */
    protected function isResponseConfirmed($response)
    {
        if ($this->encryptionHelper->isResponseMacValid($response) === true) {
            return true;
        }

        if (!empty($response['MAC']) || empty($response['PayID']) || empty($response['TransID'])) {
            return false;
        }

        try {
            $inquireResponse = $this->inquireRequest->getPaymentStatus($response['PayID'], $response['TransID']);
        } catch (\Exception $e) {
            return false;
        }
        if (empty($inquireResponse['PayID']) || $inquireResponse['PayID'] !== $response['PayID'] || ($inquireResponse['TransID'] ?? '') !== $response['TransID']) {
            return false;
        }
        // Code only shows that the inquire was successful, the status of the payment is in LastStatus
        return in_array($inquireResponse['LastStatus'] ?? '', ['OK', 'AUTHORIZED'], true);
    }

    /**
     * Checks if the TransID of the response belongs to the payment of the current checkout
     *
     * @param  \Magento\Sales\Model\Order\Payment|\Magento\Quote\Model\Quote\Payment $payment
     * @param  array $response
     * @return bool
     */
    protected function isResponseForCurrentPayment($payment, $response)
    {
        if (empty($response['TransID'])) {
            return false;
        }

        if ($payment instanceof \Magento\Sales\Model\Order\Payment) {
            // computop_transid is set before the redirect, last_trans_id is used in creditcard silent mode
            return in_array($response['TransID'], [$payment->getOrder()->getComputopTransid(), $payment->getLastTransId()], true);
        }
        return $response['TransID'] === $this->checkoutSession->getComputopNoOrderTransId();
    }

    /**
     * @param Order $order
     */
    protected function deactivateOrderQuote(Order $order)
    {
        $quoteId = $order->getQuoteId();
        if (!$quoteId) {
            return;
        }

        try {
            $quote = $this->quoteRepository->get((int)$quoteId);
        } catch (\Exception $e) {
            return;
        }

        if ($quote->getIsActive()) {
            $quote->setIsActive(false);
            $this->quoteRepository->save($quote);
        }

        $this->checkoutSession->setLastQuoteId($quoteId);
        $this->checkoutSession->setLastSuccessQuoteId($quoteId);
        $this->checkoutSession->setLastOrderId($order->getId());
        $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
    }

    /**
     * Handles return to shop
     *
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $this->checkoutSession->unsComputopCustomerIsRedirected();
        $this->checkoutSession->unsComputopCancelledPaymentMethod();

        $response = $this->encryptionHelper->decrypt($this->getRequest()->getParam('Data'), $this->getRequest()->getParam('Len'));
        $this->apiLog->addApiLogResponse($response);

        $payment = $this->getPayment();
        if (!$payment->getMethod()) { // order process probably was canceled because of fraud prevention in \Fatchip\Nexi\Observer\CancelOrderProcess
            return $this->redirectToCart();
        }

        if ($this->isResponseForCurrentPayment($payment, $response) === false || $this->isResponseConfirmed($response) === false) {
            return $this->redirectToCart();
        }
        $methodInstance = $payment->getMethodInstance();

        try {
            $methodInstance->handleResponse($payment, $response);
            if ($methodInstance instanceof RedirectNoOrder) {
                $this->checkoutSession->setComputopNoOrderRedirectResponse($response);
                return $this->_redirect($methodInstance->getFinishUrl());
            }
        } catch(\Exception $e) {
            return $this->redirectToCart();
        }

        if ($payment instanceof \Magento\Sales\Model\Order\Payment) {
            $order = $payment->getOrder();
            if ($order->getId()) {
                $this->deactivateOrderQuote($order);
            }
        }

        return $this->_redirect($this->_url->getUrl('checkout/onepage/success'));
    }
}
