<?php

namespace Fatchip\Nexi\Helper;

use Fatchip\Nexi\Model\Api\Encryption\AES;
use Fatchip\Nexi\Model\Api\Encryption\Blowfish;
use Magento\Framework\Encryption\EncryptorInterface;

class Encryption extends Base
{
    /**
     * @var Blowfish
     */
    protected $blowfish;

    /**
     * @var AES
     */
    protected $aes;

    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * Constructor
     *
     * @param \Magento\Framework\App\Helper\Context       $context
     * @param \Magento\Store\Model\StoreManagerInterface  $storeManager
     * @param \Magento\Framework\App\State                $state
     * @param Blowfish                                    $blowfish
     * @param AES                                         $aes
     * @param EncryptorInterface                          $encryptor
     */
    public function __construct(
        \Magento\Framework\App\Helper\Context $context,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Magento\Framework\App\State $state,
        Blowfish $blowfish,
        AES $aes,
        EncryptorInterface $encryptor
    ) {
        parent::__construct($context, $storeManager, $state);
        $this->blowfish = $blowfish;
        $this->aes = $aes;
        $this->encryptor = $encryptor;
    }

    /**
     * Returns the configured HMAC key
     *
     * @param  string|null $storeCode
     * @return string
     */
    public function getMacKey($storeCode = null)
    {
        return $this->getDecryptedConfigParam('mac', $storeCode);
    }

    /**
     * Returns the configured encryption password
     *
     * @param  string|null $storeCode
     * @return string
     */
    public function getPassword($storeCode = null)
    {
        return $this->getDecryptedConfigParam('password', $storeCode);
    }

    /**
     * Values saved in the admin are stored encrypted by Magento
     * Values set directly in app/etc/env.php or config.php may still be plain text, these are used as they are
     *
     * @param  string      $key
     * @param  string|null $storeCode
     * @return string
     */
    protected function getDecryptedConfigParam($key, $storeCode = null)
    {
        $value = (string)$this->getConfigParam($key, 'global', 'computop_general', $storeCode);
        if (preg_match('/^\d+:\d+:/', $value) === 1) { // Magento format "<key version>:<cipher version>:<data>"
            return $this->encryptor->decrypt($value);
        }
        return $value;
    }

    /**
     * @return Blowfish|AES
     * @throws \Exception
     */
    public function getEncryptionObject()
    {
        if ($this->getConfigParam('encryption') === 'blowfish') {
            return $this->blowfish;
        }

        if ($this->getConfigParam('encryption') === 'aes') {
            return $this->aes;
        }

        throw new \Exception('Invalid encryption method');
    }

    /**
     * @param  string  $plaintext
     * @param  integer $len
     * @param  string  $password
     * @return bool|string
     * @throws \Exception
     */
    public function encrypt($plaintext, $len, $password = false)
    {
        if ($password === false) {
            $password = $this->getPassword();
        }
        return $this->getEncryptionObject()->ctEncrypt($plaintext, $len, $password);
    }

    /**
     * @param  string  $plaintext
     * @param  integer $len
     * @param  string  $password
     * @return bool|string
     * @throws \Exception
     */
    public function decrypt($data, $len, $password = false)
    {
        // Data is a hex string (AES: IV and data separated by "-"), Len is the length of the plaintext
        if (!is_string($data) || preg_match('/^[0-9a-fA-F-]+$/', $data) !== 1 || ctype_digit((string)$len) === false) {
            return [];
        }

        if (strlen($data) > 8 * (int)$len + 96) { // max 4 bytes per character as hex, plus AES IV and padding
            return [];
        }

        if (strlen($data) > 65536) { // Paygate responses are much smaller, larger data is not decrypted
            return [];
        }
        if ($password === false) {
            $password = $this->getPassword();
        }
        return $this->getEncryptionObject()->ctDecrypt($data, $len, $password);
    }

    /**
     * Checks if the MAC of a decrypted Paygate response matches the MAC calculated with the configured HMAC key
     * Computop sends the MAC to URLSuccess, URLFailure and URLNotify
     *
     * @param  array $response
     * @return bool
     */
    public function isResponseMacValid($response)
    {
        $macKey = $this->getMacKey();
        if (empty($response['MAC']) || empty($macKey)) {
            return false;
        }

        $hashParts = [
            $response['PayID'] ?? '',
            $response['TransID'] ?? '',
            $response['mid'] ?? '', // Computop: use the MerchantID sent in the response
            $response['Status'] ?? '',
            $response['Code'] ?? '',
        ];
        $mac = hash_hmac('sha256', implode('*', $hashParts), $macKey);

        return hash_equals(strtoupper($mac), strtoupper($response['MAC']));
    }
}