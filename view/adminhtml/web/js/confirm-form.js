define([
    'jquery',
    'Magento_Ui/js/modal/confirm',
    'mage/translate'
], function ($, confirm, $t) {
    'use strict';

    return function (config, element) {
        var $form = $(element),
            confirmed = false;

        $form.find('[data-role="select-all"]').on('change', function () {
            $form.find('input[name="issue_ids[]"]').prop('checked', $(this).prop('checked'));
        });

        $form.on('submit', function (event) {
            var count;

            if (confirmed) {
                return true;
            }
            event.preventDefault();
            count = $form.find('input[name="issue_ids[]"]:checked').length;

            if (!count) {
                confirm({
                    title: $t('Nothing selected'),
                    content: $t('Select at least one row first.'),
                    buttons: [{
                        text: $t('OK'),
                        class: 'action-primary action-accept',
                        click: function () {
                            this.closeModal(true);
                        }
                    }]
                });

                return false;
            }

            confirm({
                title: config.title || $t('Create compensations'),
                content: (config.message || '').replace('%1', String(count)),
                actions: {
                    confirm: function () {
                        confirmed = true;
                        element.submit();
                    }
                }
            });

            return false;
        });
    };
});
