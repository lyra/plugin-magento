<?php
/**
 * Copyright © Lyra Network.
 * This file is part of PayZen plugin for Magento 2. See COPYING.md for license details.
 *
 * @author    Lyra Network (https://www.lyra.com/)
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */
namespace Lyranetwork\Payzen\Block\Adminhtml\System\Config\Form\Field;

/**
 * Custom renderer for the notify URL.
 */
class NotifyUrl extends Label
{
    /**
     * @var \Lyranetwork\Payzen\Helper\Data
     */
    protected $dataHelper;

    /**
     * @param \Lyranetwork\Payzen\Block\Adminhtml\System\Config\Form\Field\Context $context
     * @param \Lyranetwork\Payzen\Helper\Data $dataHelper
     * @param array $data
     */
    public function __construct(
        \Lyranetwork\Payzen\Block\Adminhtml\System\Config\Form\Field\Context $context,
        \Lyranetwork\Payzen\Helper\Data $dataHelper,
        array $data = []
    ) {
        $this->dataHelper = $dataHelper;

        parent::__construct($context, $data);
    }

    /**
     * Unset some non-related element parameters.
     *
     * @param \Magento\Framework\Data\Form\Element\AbstractElement $element
     * @return string
     */
    public function render(\Magento\Framework\Data\Form\Element\AbstractElement $element)
    {
        $fieldConfig = $element->getData('field_config');
        $notifyUrl = $this->dataHelper->getConfiguredNotifyUrl($fieldConfig['id']);
        $element->setValue($notifyUrl !== null ? $notifyUrl : '');

        if (($element->getComment() != null) && (strpos($element->getComment(), '<img') === false)) {
            $warnImg = $this->getViewFileUrl('Lyranetwork_Payzen::images/warn.png');
            $comment = '<img src="' . $warnImg . '" style="vertical-align: middle; padding-right: 5px; height: 30px;"/>';
            $comment .= '<span style="color: red; font-weight: bold; display: inline-block; width: 88%; vertical-align: middle;">'
                . $element->getComment() . '</span>';
            $element->setComment($comment);
        }

        return parent::render($element);
    }
}
