<?php

namespace Fatchip\Nexi\Helper;

use Fatchip\Nexi\Model\ComputopConfig;
use Fatchip\Nexi\Model\Method\BaseMethod;
use Fatchip\Nexi\Model\Method\PayPal;
use Fatchip\Nexi\Model\Method\ServerToServerPayment;
use Fatchip\Nexi\Model\Source\CaptureMethods;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order as CoreOrder;

class Order extends Base
{
    /**
     * InvoiceService object
     *
     * @var InvoiceService
     */
    protected $invoiceService;

    /**
     * InvoiceSender object
     *
     * @var InvoiceSender
     */
    protected $invoiceSender;

    /**
     * Order factory
     *
     * @var \Magento\Sales\Model\OrderFactory
     */
    protected $orderFactory;

    /**
     * @var \Fatchip\Nexi\Helper\Database
     */
    protected $databaseHelper;

    /**
     * @var \Fatchip\Nexi\Helper\Api
     */
    protected $apiHelper;

    /**
     * Constructor
     *
     * @param \Magento\Framework\App\Helper\Context      $context
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \Magento\Framework\App\State               $state
     * @param InvoiceService                             $invoiceService
     * @param InvoiceSender                              $invoiceSender
     * @param \Magento\Sales\Model\OrderFactory          $orderFactory
     * @param \Fatchip\Nexi\Helper\Database              $databaseHelper
     * @param \Fatchip\Nexi\Helper\Api                   $apiHelper
     */
    public function __construct(
        \Magento\Framework\App\Helper\Context $context,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Magento\Framework\App\State $state,
        InvoiceService $invoiceService,
        InvoiceSender $invoiceSender,
        \Magento\Sales\Model\OrderFactory $orderFactory,
        \Fatchip\Nexi\Helper\Database $databaseHelper,
        \Fatchip\Nexi\Helper\Api $apiHelper
    ) {
        parent::__construct($context, $storeManager, $state);
        $this->invoiceService = $invoiceService;
        $this->invoiceSender = $invoiceSender;
        $this->orderFactory = $orderFactory;
        $this->databaseHelper = $databaseHelper;
        $this->apiHelper = $apiHelper;
    }

    /**
     * @param string $incrementId
     * @return CoreOrder
     */
    public function getOrderByIncrementId($incrementId)
    {
        $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
        if ($order && $order->getId()) {
            return $order;
        }
        return null;
    }

    /**
     * @param string $transId
     * @return CoreOrder|null
     */
    public function getOrderByTransId($transId)
    {
        $incrementId = $this->databaseHelper->getIncrementIdByTransId($transId);
        if (empty($incrementId)) {
            $incrementId = $this->apiHelper->removePrefixSuffix($transId);
        }
        return $this->getOrderByIncrementId($incrementId);
    }

    /**
     * Checks if a notify may change the given order
     *
     * @param  CoreOrder $order
     * @return bool
     */
    public function isNotifyApplicable(CoreOrder $order)
    {
        if (!$order->getPayment()->getMethodInstance() instanceof BaseMethod) {
            return false;
        }

        if (in_array($order->getState(), [CoreOrder::STATE_CANCELED, CoreOrder::STATE_CLOSED])) {
            return false;
        }
        return true;
    }

    /**
     * A successful payment can arrive after the order was canceled (e.g. by the cronjob for expired orders)
     * The order stays canceled, the comment shows the merchant that the payment has to be checked
     *
     * @param  CoreOrder $order
     * @param  array     $response
     * @return void
     */
    public function addPaymentAfterCancelComment(CoreOrder $order, $response)
    {
        if ($order->getState() !== CoreOrder::STATE_CANCELED) {
            return;
        }

        if (!in_array(strtoupper($response['Status'] ?? ''), ['OK', 'AUTHORIZED'], true)) {
            return;
        }

        $order->addCommentToStatusHistory(__(
            'Nexi: Payment received for the canceled order (Status: %1, PayID: %2). Please check the payment in the Nexi backend.',
            $response['Status'],
            $response['PayID'] ?? ''
        ));
        $order->save();
    }

    /**
     * @param $order
     * @return void
     */
    public function createInvoice($order, $responseTransId = null)
    {
        $methodInstance = $order->getPayment()->getMethodInstance();
        if ($methodInstance->getCaptureMode() == CaptureMethods::CAPTURE_AUTO) {
            if ($order->getInvoiceCollection()->count() == 0) {
                $transId = $order->getPayment()->getLastTransId();
                if ($methodInstance instanceof ServerToServerPayment || ($methodInstance instanceof PayPal && $methodInstance->isExpressAuthStep())) {
                    $transId = $responseTransId;
                }

                $invoice = $this->invoiceService->prepareInvoice($order);
                $invoice->setRequestedCaptureCase(Invoice::NOT_CAPTURE);
                $invoice->setTransactionId($transId);
                $invoice->register();
                $invoice->pay();
                $invoice->save();

                $order->save();

                $this->invoiceSender->send($invoice);
            }
        }
    }
}
