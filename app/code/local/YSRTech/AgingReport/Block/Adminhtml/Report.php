<?php
/**
 * YSRTech AgingReport Block
 *
 * Builds the A/R aging dataset as of a given snapshot date.
 *
 * Order inclusion guards:
 *   - CC/gateway orders excluded via payment_method != 'authorizenet'.
 *   - Orders paid by card are left out (payment methods excluded in the settings), and only
 *     orders in one base currency are added up (currency filter).
 *   - Historical order status at the snapshot date resolved via
 *     sales_flat_order_status_history (most recent record <= snapshot_date).
 *     Included: shipped_unpaid, complete_ship, processing, pending,
 *               pending_payment, payment_review, holded.
 *     Excluded: complete_reconciled, complete_unreconciled, complete_paid,
 *               complete, closed, canceled, fraud, paypal_* reversals.
 *     Because history is used, a backdated snapshot (e.g. 2026-01-31) will
 *     show an order as shipped_unpaid even if it was later marked complete_paid.
 *
 * Payment status is derived by comparing the sum of any credit memos on the
 * parent order against the order grand_total:
 *   - credited == 0          → Unpaid
 *   - 0 < credited < total   → Partial
 * The outstanding balance (grand_total − credited) is what feeds every
 * customer/bucket/grand total. Only credit memos created on or before the
 * snapshot date are counted, so a backdated report reflects the balance as it
 * stood on that date.
 *
 * Optional filters: website (via the order's store_id; the currency follows
 * the website's base currency) and customer group (the order's
 * customer_group_id).
 *
 * @category   YSRTech
 * @package    YSRTech_AgingReport
 */
class YSRTech_AgingReport_Block_Adminhtml_Report extends Mage_Adminhtml_Block_Template
{
    /** @var string|null */
    protected $_snapshotDate;

    /** @var string|null base currency shown */
    protected $_currencyCode;

    /** @var int|null  0 = all websites */
    protected $_websiteId;

    /** @var int|null|false  null = all groups; false = not yet resolved */
    protected $_customerGroupId = false;

    /** Ordered aging bucket labels used as array keys throughout the module. */
    protected static $_buckets = array('0-30', '31-60', '61-90', '91-120', '120+');

    public function _construct()
    {
        parent::_construct();
        $this->setTemplate('ysrtech/agingreport/report.phtml');
    }

    // -------------------------------------------------------------------------
    // Date helpers
    // -------------------------------------------------------------------------

    /** Settings: System > Configuration > Sales > A/R Aging Report */
    public function getExcludedMethods()
    {
        return $this->_list('ysrtech_agingreport/general/excluded_methods') ?: ['authorizenet'];
    }

    public function getOpenStatuses()
    {
        return $this->_list('ysrtech_agingreport/general/open_statuses')
            ?: ['shipped_unpaid', 'complete_ship', 'processing', 'pending', 'pending_payment', 'payment_review', 'holded'];
    }

    protected function _list($path)
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) Mage::getStoreConfig($path))), 'strlen'));
    }

    /** @return string[] base currencies of the websites (amounts are never added across them) */
    public function getCurrencyCodes()
    {
        $codes = [];
        foreach (Mage::app()->getWebsites() as $website) {
            $codes[(string) $website->getBaseCurrencyCode()] = true;
        }
        ksort($codes);
        return array_keys($codes);
    }

    public function setCurrencyCode($code)
    {
        $this->_currencyCode = in_array($code, $this->getCurrencyCodes(), true) ? $code : null;
        return $this;
    }

    public function getCurrencyCode()
    {
        // A selected website always reports in its own base currency.
        if ($websiteId = $this->getWebsiteId()) {
            return (string) Mage::app()->getWebsite($websiteId)->getBaseCurrencyCode();
        }
        if (!$this->_currencyCode) {
            $default = (string) Mage::app()->getStore(Mage_Core_Model_App::ADMIN_STORE_ID)->getBaseCurrencyCode();
            $codes = $this->getCurrencyCodes();
            $this->_currencyCode = in_array($default, $codes, true) ? $default : (string) reset($codes);
        }
        return $this->_currencyCode;
    }

    // -------------------------------------------------------------------------
    // Website / customer group filters
    // -------------------------------------------------------------------------

    /**
     * @param int $websiteId  0 = all websites
     * @return $this
     */
    public function setWebsiteId($websiteId)
    {
        $this->_websiteId = (int) $websiteId;
        return $this;
    }

    /** @return int  selected website ID, 0 = all (unknown IDs resolve to 0) */
    public function getWebsiteId()
    {
        if ($this->_websiteId === null) {
            $this->_websiteId = (int) $this->getRequest()->getParam('website_id', 0);
        }
        if ($this->_websiteId && !array_key_exists($this->_websiteId, $this->getWebsites())) {
            $this->_websiteId = 0;
        }
        return $this->_websiteId;
    }

    /** @return array  [website_id => ['name' => ..., 'currency' => ...]] */
    public function getWebsites()
    {
        $websites = [];
        foreach (Mage::app()->getWebsites() as $website) {
            $websites[(int) $website->getId()] = [
                'name'     => $website->getName(),
                'currency' => (string) $website->getBaseCurrencyCode(),
            ];
        }
        return $websites;
    }

    /**
     * @param int|string|null $groupId  '' / null = all groups (0 is NOT LOGGED IN)
     * @return $this
     */
    public function setCustomerGroupId($groupId)
    {
        $this->_customerGroupId = ($groupId === null || $groupId === '') ? null : (int) $groupId;
        return $this;
    }

    /** @return int|null  selected customer group ID, null = all (unknown IDs resolve to null) */
    public function getCustomerGroupId()
    {
        if ($this->_customerGroupId === false) {
            $this->setCustomerGroupId($this->getRequest()->getParam('customer_group_id', ''));
        }
        if ($this->_customerGroupId !== null
            && !array_key_exists($this->_customerGroupId, $this->getCustomerGroups())
        ) {
            $this->_customerGroupId = null;
        }
        return $this->_customerGroupId;
    }

    /** @return array  [customer_group_id => code] */
    public function getCustomerGroups()
    {
        if ($this->getData('customer_groups') === null) {
            $groups = [];
            $collection = Mage::getModel('customer/group')->getCollection()
                ->setOrder('customer_group_code', 'ASC');
            foreach ($collection as $group) {
                $groups[(int) $group->getId()] = $group->getCustomerGroupCode();
            }
            $this->setData('customer_groups', $groups);
        }
        return $this->getData('customer_groups');
    }

    /**
     * Short description of which orders the report shows (under the title).
     *
     * @return string  plain text (escape before output)
     */
    public function getReportDescription()
    {
        return $this->__('Orders not paid at checkout that were still open on the as-of date, less credit memos up to that date. Fully credited orders are hidden.');
    }

    /**
     * The settings behind the description (tooltip): open statuses and the
     * payment methods left out.
     *
     * @return string  plain text, one item per line (escape before output)
     */
    public function getReportDescriptionDetails()
    {
        $methods = [];
        foreach ($this->getExcludedMethods() as $code) {
            $title = trim((string) Mage::getStoreConfig('payment/' . $code . '/title'));
            $methods[] = $title !== '' ? $title : $code;
        }
        $labels   = Mage::getSingleton('sales/order_config')->getStatuses();
        $statuses = [];
        foreach ($this->getOpenStatuses() as $code) {
            $statuses[] = isset($labels[$code]) ? $labels[$code] : $code;
        }
        return implode("\n", [
            $this->__('Open statuses: %s.', implode(', ', $statuses)),
            $this->__('Payment methods left out: %s.', implode(', ', array_unique($methods))),
            $this->__('Settings: System > Configuration > Sales > A/R Aging Report.'),
        ]);
    }

    public function getDefaultSnapshotDate()
    {
        return date('Y-m-d');
    }

    /**
     * @param string $date  YYYY-MM-DD
     * @return $this
     */
    public function setSnapshotDate($date)
    {
        $this->_snapshotDate = $date;
        return $this;
    }

    public function getSnapshotDate()
    {
        if (!$this->_snapshotDate) {
            $this->_snapshotDate = $this->getDefaultSnapshotDate();
        }
        return $this->_snapshotDate;
    }

    // -------------------------------------------------------------------------
    // URL helpers
    // -------------------------------------------------------------------------

    public function getRefreshUrl()
    {
        return $this->getUrl('*/*/refresh');
    }

    // -------------------------------------------------------------------------
    // Core report data
    // -------------------------------------------------------------------------

    /**
     * Format an amount using the store's default currency symbol.
     *
     * @param  float $amount
     * @return string  e.g. "$1,250.00"
     */
    protected function _formatCurrency($amount)
    {
        return Mage::getModel('directory/currency')->load($this->getCurrencyCode())->formatTxt((float) $amount);
    }

    /**
     * Return the aging bucket label for a given number of days outstanding.
     *
     * @param  int $days
     * @return string
     */
    protected function _bucket($days)
    {
        if ($days <= 30)  return '0-30';
        if ($days <= 60)  return '31-60';
        if ($days <= 90)  return '61-90';
        if ($days <= 120) return '91-120';
        return '120+';
    }

    /**
     * Execute the aging query and return a fully-structured, pre-formatted
     * result array suitable for both the phtml template and JSON AJAX responses.
     *
     * The snapshot_date acts as the "as of" date:
     *   - Only invoices created on or before that date are included.
     *   - Days outstanding = DATEDIFF(snapshot_date, invoice_date).
     *
     * Return shape:
     * <pre>
     * [
     *   'snapshot_date' => '2026-02-28',
     *   'buckets'       => ['0-30', '31-60', '61-90', '91-120', '120+'],
     *   'customers'     => [
     *     [
     *       'name'         => 'ACME Corp',
     *       'invoices'     => [
     *         [
     *           'order_number'    => '100000001',
     *           'order_date'      => '2026-01-15',
     *           'order_total'     => '$500.00',
     *           'order_total_raw' => 500.00,
     *           'days_outstanding'  => 44,
     *           'aging_bucket'      => '31-60',
     *           'payment_status'    => 'Unpaid',   // or 'Partial'
     *         ], ...
     *       ],
     *       'bucket_totals' => [
     *         '0-30'       => '$0.00',  '0-30_raw'   => 0.0,
     *         '31-60'      => '$500.00','31-60_raw'  => 500.0,
     *         ...
     *       ],
     *       'total'     => '$500.00',
     *       'total_raw' => 500.0,
     *     ], ...
     *   ],
     *   'grand_totals'    => [ '0-30' => '$500.00', '0-30_raw' => 500.0, ... ],
     *   'grand_total'     => '$500.00',
     *   'grand_total_raw' => 500.0,
     * ]
     * </pre>
     *
     * @return array
     */
    public function getAgingData()
    {
        $snapshotDate = $this->getSnapshotDate();

        $resource          = Mage::getSingleton('core/resource');
        $read              = $resource->getConnection('core_read');
        $orderTable        = $resource->getTableName('sales/order');
        $cmTable           = $resource->getTableName('sales/creditmemo');
        $orderAddrTable    = $resource->getTableName('sales/order_address');
        $orderPayTable     = $resource->getTableName('sales/order_payment');
        $statusHistTable   = $resource->getTableName('sales/order_status_history');

        // quote() prevents SQL injection — the value is embedded inside the SQL
        // string below only via this quoted form.
        $snapshotQuoted = $read->quote($snapshotDate);

        /*
         * Main aging query
         * ─────────────────────────────────────────────────────────────────────
         * • Order-based (no invoice join): one row per order from SO table.
         * • CC/gateway orders excluded via payment_method != 'authorizenet'.
         * • Order STATUS is resolved historically: the correlated subquery on
         *   sales_flat_order_status_history finds the most recent status record
         *   with created_at <= snapshot_date, so backdated snapshots correctly
         *   reflect the order's status as it was on that date — not today.
         * • Subquery sums credit memos per order (created on or before the
         *   snapshot date) to compute the outstanding balance.
         */
        $excludedMethods = implode(', ', array_map([$read, 'quote'], $this->getExcludedMethods()));
        $openStatuses    = implode(', ', array_map([$read, 'quote'], $this->getOpenStatuses()));
        $currencyQuoted  = $read->quote($this->getCurrencyCode());

        // Optional website filter: orders placed in that website's store views
        // (store IDs int-cast before embedding).
        $websiteFilterSql = '';
        $websiteId        = $this->getWebsiteId();
        if ($websiteId) {
            $storeIds = array_map('intval', Mage::app()->getWebsite($websiteId)->getStoreIds());
            $websiteFilterSql = $storeIds
                ? 'AND so.store_id IN (' . implode(',', $storeIds) . ')'
                : 'AND 1 = 0';
        }

        // Optional customer group filter (int-cast before embedding).
        $groupFilterSql  = '';
        $customerGroupId = $this->getCustomerGroupId();
        if ($customerGroupId !== null) {
            $groupFilterSql = 'AND so.customer_group_id = ' . (int) $customerGroupId;
        }

        // store_id → website name, for the per-order Website column.
        $storeWebsiteNames = [];
        foreach (Mage::app()->getStores() as $store) {
            $storeWebsiteNames[(int) $store->getId()] = $store->getWebsite()->getName();
        }
        $sql = "
            SELECT
                CASE
                    WHEN NULLIF(TRIM(soa.company), '') IS NOT NULL
                        THEN TRIM(soa.company)
                    ELSE CONCAT(
                            TRIM(soa.lastname), ', ',
                            TRIM(soa.firstname)
                         )
                END                           AS customer_name,
                so.increment_id               AS order_number,
                so.store_id                   AS store_id,
                DATE(so.created_at)           AS order_date,
                so.base_grand_total           AS order_total,
                DATEDIFF({$snapshotQuoted}, DATE(so.created_at))
                                              AS days_outstanding,
                CASE
                    WHEN DATEDIFF({$snapshotQuoted}, DATE(so.created_at)) <=  30 THEN '0-30'
                    WHEN DATEDIFF({$snapshotQuoted}, DATE(so.created_at)) <=  60 THEN '31-60'
                    WHEN DATEDIFF({$snapshotQuoted}, DATE(so.created_at)) <=  90 THEN '61-90'
                    WHEN DATEDIFF({$snapshotQuoted}, DATE(so.created_at)) <= 120 THEN '91-120'
                    ELSE '120+'
                END                           AS aging_bucket,
                COALESCE((
                    SELECT SUM(scm.grand_total)
                    FROM   {$cmTable} scm
                    WHERE  scm.order_id = so.entity_id
                      AND  DATE(scm.created_at) <= {$snapshotQuoted}
                ), 0)                         AS total_credited
            FROM  {$orderTable} so
            INNER JOIN {$orderAddrTable} soa
                   ON  soa.parent_id   = so.entity_id
                   AND soa.address_type = 'billing'
            INNER JOIN {$orderPayTable} sop
                   ON  sop.parent_id = so.entity_id
            WHERE  sop.method NOT IN ({$excludedMethods})
              AND  so.base_currency_code = {$currencyQuoted}
              AND  DATE(so.created_at) <= {$snapshotQuoted}
              {$websiteFilterSql}
              {$groupFilterSql}
              AND  (
                       SELECT sosh.status
                       FROM   {$statusHistTable} sosh
                       WHERE  sosh.parent_id  = so.entity_id
                         AND  sosh.created_at <= {$snapshotQuoted}
                       ORDER BY sosh.created_at DESC, sosh.entity_id DESC
                       LIMIT  1
                   ) IN ({$openStatuses})
            ORDER BY customer_name ASC,
                     so.created_at  ASC
        ";

        $rows = $read->fetchAll($sql);

        // ─── Aggregate into customer buckets ──────────────────────────────────
        $buckets      = self::$_buckets;
        $customers    = array();                              // keyed by name
        $grandTotals  = array_fill_keys($buckets, 0.0);
        $grandTotal   = 0.0;

        foreach ($rows as $row) {
            $customerName  = $row['customer_name'];
            $bucket        = $row['aging_bucket'];
            $invoiceTotal  = (float)$row['order_total'];
            $totalCredited = (float)$row['total_credited'];

            // Skip invoices whose credit-memo total fully covers the invoice amount
            if ($totalCredited >= $invoiceTotal && $invoiceTotal > 0) {
                continue;
            }

            $paymentStatus = ($totalCredited > 0) ? 'Partial' : 'Unpaid';
            // Outstanding balance — this (not the order total) feeds all totals.
            $balance       = round($invoiceTotal - $totalCredited, 4);
            $storeId       = (int) $row['store_id'];
            $websiteName   = isset($storeWebsiteNames[$storeId]) ? $storeWebsiteNames[$storeId] : '';

            if (!isset($customers[$customerName])) {
                $customers[$customerName] = array(
                    'name'          => $customerName,
                    'invoices'      => array(),
                    'order_count'   => 0,
                    'bucket_totals' => array_fill_keys($buckets, 0.0),
                    'total_raw'     => 0.0,
                );
            }

            $customers[$customerName]['invoices'][] = array(
                'order_number'    => $row['order_number'],
                'order_date'      => $row['order_date'],
                'website'         => $websiteName,
                'order_total'     => $this->_formatCurrency($invoiceTotal),
                'order_total_raw' => $invoiceTotal,
                'credited'        => $this->_formatCurrency($totalCredited),
                'credited_raw'    => $totalCredited,
                'balance'         => $this->_formatCurrency($balance),
                'balance_raw'     => $balance,
                'days_outstanding'  => (int)$row['days_outstanding'],
                'aging_bucket'      => $bucket,
                'payment_status'    => $paymentStatus,
            );

            $customers[$customerName]['order_count']             += 1;
            $customers[$customerName]['bucket_totals'][$bucket]  += $balance;
            $customers[$customerName]['total_raw']                += $balance;
            $grandTotals[$bucket]                                 += $balance;
            $grandTotal                                           += $balance;
        }

        // ─── Sort customers by total AR descending ────────────────────────────
        uasort($customers, function($a, $b) {
            return $b['total_raw'] > $a['total_raw'] ? 1 : ($b['total_raw'] < $a['total_raw'] ? -1 : 0);
        });

        // ─── Format customer-level values ─────────────────────────────────────
        $formattedCustomers = array();
        foreach ($customers as $customerName => $customer) {
            $fmtBuckets = array();
            foreach ($buckets as $b) {
                $fmtBuckets[$b]          = $this->_formatCurrency($customer['bucket_totals'][$b]);
                $fmtBuckets[$b . '_raw'] = $customer['bucket_totals'][$b];
            }
            $formattedCustomers[] = array(
                'name'        => $customerName,
                'order_count' => $customer['order_count'],
                'invoices'    => $customer['invoices'],
                'bucket_totals' => $fmtBuckets,
                'total'         => $this->_formatCurrency($customer['total_raw']),
                'total_raw'     => $customer['total_raw'],
            );
        }

        // ─── Format grand totals ───────────────────────────────────────────────
        $fmtGrandTotals = array();
        foreach ($buckets as $b) {
            $fmtGrandTotals[$b]          = $this->_formatCurrency($grandTotals[$b]);
            $fmtGrandTotals[$b . '_raw'] = $grandTotals[$b];
        }

        return array(
            'snapshot_date'   => $snapshotDate,
            'website_id'      => $websiteId,
            'customer_group_id' => $customerGroupId,
            'currency'        => $this->getCurrencyCode(),
            'buckets'         => $buckets,
            'customers'       => $formattedCustomers,
            'grand_totals'    => $fmtGrandTotals,
            'grand_total'     => $this->_formatCurrency($grandTotal),
            'grand_total_raw' => $grandTotal,
        );
    }
}
