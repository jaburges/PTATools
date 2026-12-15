(function($) {
    'use strict';

    function config() {
        return window.azureAdminMenuEditor || {};
    }

    function currentRole() {
        return $('#azure-ame-role').val() || config().defaultRole || '';
    }

    function hiddenFor(role) {
        var hidden = config().hidden || {};
        return hidden[role] ? hidden[role].slice() : [];
    }

    function lockedFor(role) {
        var locked = config().locked || {};
        return locked[role] || [];
    }

    function setRowState($row, visible, disabled) {
        var $box = $row.is('label')
            ? $row.find('.azure-ame-check').first()
            : $row.children('.azure-ame-row').find('.azure-ame-check').first();
        $row.toggleClass('is-hidden', !visible);
        $row.toggleClass('is-locked', disabled);
        $box.prop('checked', visible);
        $box.prop('disabled', disabled);
    }

    function updateChildren($item, parentVisible) {
        $item.find('.azure-ame-child').each(function() {
            var $child = $(this);
            var disabled = this.hidden || !parentVisible || $child.data('locked');
            setRowState($child, parentVisible && $child.data('ownVisible'), disabled);
        });
    }

    function applyRole(role) {
        var hidden = hiddenFor(role);
        var locked = lockedFor(role);
        var eligible = (config().eligible || {})[role] || [];
        $('#azure-ame-lock-note').prop('hidden', role !== 'administrator');
        $('#azure-ame-empty').prop('hidden', eligible.length !== 0);
        $('#azure-ame-sidebar').prop('hidden', eligible.length === 0);
        $('#azure-ame-save').prop('disabled', eligible.length === 0);

        $('#azure-ame-sidebar .azure-ame-item').each(function() {
            var $item = $(this);
            var parentId = $item.attr('data-id');
            var parentLocked = locked.indexOf(parentId) !== -1;
            var parentVisible = parentLocked || hidden.indexOf(parentId) === -1;
            this.hidden = eligible.indexOf(parentId) === -1;
            setRowState($item, parentVisible, this.hidden || parentLocked);
            $item.find('.azure-ame-child').each(function() {
                var $child = $(this);
                var childId = $child.attr('data-id');
                var childLocked = locked.indexOf(childId) !== -1;
                this.hidden = eligible.indexOf(childId) === -1;
                $child.data('locked', childLocked);
                $child.data('ownVisible', childLocked || hidden.indexOf(childId) === -1);
            });
            updateChildren($item, parentVisible);
        });
    }

    $(function() {
        if (!$('#azure-ame-sidebar').length) {
            return;
        }

        applyRole(currentRole());

        $('#azure-ame-role').on('change', function() {
            applyRole(currentRole());
            $('#azure-ame-status').text('');
        });

        $('#azure-ame-sidebar').on('change', '.azure-ame-check', function() {
            var $box = $(this);
            var $item = $box.closest('.azure-ame-item');
            var isParent = $box.closest('.azure-ame-child').length === 0;
            if (isParent) {
                var checked = $box.prop('checked');
                $item.toggleClass('is-hidden', !checked);
                updateChildren($item, checked);
            } else {
                $box.closest('.azure-ame-child').data('ownVisible', this.checked)
                    .toggleClass('is-hidden', !this.checked);
            }
        });

        $('#azure-ame-save').on('click', function() {
            var role = currentRole();
            var $status = $('#azure-ame-status');
            var $btn = $(this);
            var editable = [];
            var hidden = [];
            $('#azure-ame-sidebar .azure-ame-check:enabled').each(function() {
                editable.push(this.value);
                if (!this.checked) {
                    hidden.push(this.value);
                }
            });
            $('#azure-ame-role').prop('disabled', true);
            $btn.prop('disabled', true);
            $status.text('Saving…');
            $.post(config().ajaxUrl, {
                action: 'azure_save_admin_menu_visibility',
                nonce: config().nonce,
                role: role,
                editable: JSON.stringify(editable),
                hidden: JSON.stringify(hidden)
            }).done(function(res) {
                if (res && res.success) {
                    config().hidden[role] = res.data.hidden || [];
                    $status.text('Saved');
                    applyRole(role);
                } else {
                    $status.text((res && res.data) ? res.data : 'Save failed');
                }
            }).fail(function() {
                $status.text('Save failed');
            }).always(function() {
                $('#azure-ame-role').prop('disabled', false);
                $btn.prop('disabled', false);
            });
        });
    });
})(jQuery);
