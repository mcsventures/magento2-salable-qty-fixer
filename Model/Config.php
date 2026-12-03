<?php
declare(strict_types=1);

namespace Mconnect\SalableQtyFixer\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Inventory reservations are global, so every value is read at default scope.
 */
class Config
{
    private const PREFIX = 'mconnect_salable_qty_fixer/';
    private const XML_PATH_GENERAL_EMAIL = 'trans_email/ident_general/email';

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'general/enabled');
    }

    public function getBunchSize(): int
    {
        $value = (int)$this->scopeConfig->getValue(self::PREFIX . 'general/bunch_size');
        return $value > 0 ? $value : 50;
    }

    public function getTimeLimit(): int
    {
        $value = (int)$this->scopeConfig->getValue(self::PREFIX . 'general/time_limit');
        return $value > 0 ? $value : 0;
    }

    public function isScheduleEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::PREFIX . 'schedule/enabled');
    }

    public function isReportEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::PREFIX . 'report/enabled');
    }

    public function isCompensationEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::PREFIX . 'compensation/enabled');
    }

    public function getRetentionDays(): int
    {
        $value = (int)$this->scopeConfig->getValue(self::PREFIX . 'log/retention_days');
        return $value > 0 ? $value : 365;
    }

    public function getSenderIdentity(): string
    {
        $value = trim((string)$this->scopeConfig->getValue(self::PREFIX . 'report/sender'));
        return $value !== '' ? $value : 'general';
    }

    /**
     * @return string[]
     */
    public function getRecipients(): array
    {
        $result = [];
        foreach (explode(',', (string)$this->scopeConfig->getValue(self::PREFIX . 'report/recipients')) as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result[] = $email;
            }
        }
        if (!$result) {
            $fallback = trim((string)$this->scopeConfig->getValue(self::XML_PATH_GENERAL_EMAIL));
            if ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
                $result[] = $fallback;
            }
        }
        return array_values(array_unique($result));
    }
}
