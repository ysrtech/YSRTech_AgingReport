<?php
/**
 * YSRTech AgingReport Adminhtml Controller
 *
 * @category   YSRTech
 * @package    YSRTech_AgingReport
 */
class YSRTech_AgingReport_Adminhtml_AgingreportController extends Mage_Adminhtml_Controller_Action
{
    /**
     * Main page — renders the full dashboard layout.
     */
    public function indexAction()
    {
        $this->loadLayout();
        $this->_setActiveMenu('sales/agingreport');
        $this->_title($this->__('Sales'))->_title($this->__('A/R Aging Report'));
        $this->renderLayout();
    }

    /**
     * AJAX action — returns JSON aging data for a given snapshot date.
     *
     * POST params:
     *   snapshot_date  YYYY-MM-DD  (required)
     *   currency       string      (optional; ignored when a website is chosen)
     *   website_id     int         (optional, 0 = all websites)
     *   customer_group_id int      (optional, '' = all groups)
     *   form_key       string      (CSRF token, validated by Mage_Core)
     */
    public function refreshAction()
    {
        $snapshotDate = $this->getRequest()->getParam('snapshot_date');

        // Validate strict YYYY-MM-DD format to prevent any injection path
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$snapshotDate)) {
            $snapshotDate = date('Y-m-d');
        }

        /** @var YSRTech_AgingReport_Block_Adminhtml_Report $block */
        $block = $this->getLayout()->createBlock('ysrtech_agingreport/adminhtml_report');
        $block->setSnapshotDate($snapshotDate);
        $block->setWebsiteId((int) $this->getRequest()->getParam('website_id', 0));
        $block->setCustomerGroupId((string) $this->getRequest()->getParam('customer_group_id', ''));
        $block->setCurrencyCode((string) $this->getRequest()->getParam('currency'));

        $data = $block->getAgingData();

        $this->getResponse()->setHeader('Content-type', 'application/json');
        $this->getResponse()->setBody(Mage::helper('core')->jsonEncode($data));
    }

    /**
     * ACL permission check.
     */
    protected function _isAllowed(): bool
    {
        return Mage::getSingleton('admin/session')->isAllowed('sales/agingreport');
    }
}
