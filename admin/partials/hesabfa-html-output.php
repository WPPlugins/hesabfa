<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Html_output {
    public static function init($options = array()) {
        if (!empty($options)) {
            foreach ($options as $value) {
                if (!isset($value['type'])) continue;
                if (!isset($value['id'])) $value['id'] = '';
                if (!isset($value['title'])) $value['title'] = isset($value['name']) ? $value['name'] : '';
                if (!isset($value['class'])) $value['class'] = '';
                if (!isset($value['css'])) $value['css'] = '';
                if (!isset($value['default'])) $value['default'] = '';
                if (!isset($value['desc'])) $value['desc'] = '';
                if (!isset($value['desc_tip'])) $value['desc_tip'] = false;
                $custom_attributes = array();
                if (!empty($value['custom_attributes']) && is_array($value['custom_attributes'])) {
                    foreach ($value['custom_attributes'] as $attribute => $attribute_value) {
                        $custom_attributes[] = esc_attr($attribute) . '="' . esc_attr($attribute_value) . '"';
                    }
                }

                $help = $value['help'] ?? '';
                if (true === $value['desc_tip']) {
                    $description = '';
                    $tip = $value['desc'];
                } elseif (!empty($value['desc_tip'])) {
                    $description = $value['desc'];
                    $tip = $value['desc_tip'];
                } elseif (!empty($value['desc'])) {
                    $description = $value['desc'];
                    $tip = '';
                } else {
                    $description = $tip = '';
                }
                if ($description && in_array($value['type'], array('textarea', 'radio'))) {
                    $description = '<p style="margin-top:0" class="hesabfa-p">' . wp_kses_post($description) . '</p>';
                } elseif ($description && in_array($value['type'], array('checkbox'))) {
                    $description = wp_kses_post($description);
                } elseif ($description) {
                }
                if (isset($value['placeholder']) && !empty($value['placeholder'])) {
                    $placeholder = $value['placeholder'];
                } else {
                    $placeholder = '';
                }
                if ($tip && in_array($value['type'], array('checkbox'))) {

                    $tip = '<p class="description hesabfa-p">' . $tip . '</p>';
                }
                switch ($value['type']) {
                    case 'title':
                        if (!empty($value['title'])) {
                            echo '<h3 class="hesabfa-tab-page-title">' . esc_html($value['title']) . '</h3>';
                        }
                        if (!empty($value['desc'])) {
                            echo esc_html(wpautop(wptexturize(wp_kses_post($value['desc']))));
                        }
                        echo '<table class="form-table hesabfa-p">' . "\n\n";
                        break;
                    case 'sectionend':
                        echo '</table>';
                        break;
                    case 'text':
                    case 'email':
                    case 'number':
                    case 'color' :
                    case 'password' :
                        $type = $value['type'];
                        $class = '';
                        $option_value = self::get_option($value['id'], $value['default']);
                        if ($value['type'] == 'color') {
                            $type = 'text';
                            $value['class'] .= 'colorpick';
                            $description .= '<div id="colorPickerDiv_' . esc_attr($value['id']) . '" class="colorpickdiv" style="z-index: 100;background:#eee;border:1px solid #ccc;position:absolute;display:none;"></div>';
                        }
                        ?><tr style="vertical-align: top">
                            <th scope="row" class="titledesc">
                                <label for="<?php echo esc_attr($value['id']); ?>"><?php echo esc_html($value['title']); ?></label><?php self::help_icon($help); ?>
                                <?php echo esc_html($tip); ?>
                            </th>
                            <td class="forminp forminp-<?php echo esc_html(sanitize_title($value['type'])) ?>">
                                <input
                                    name="<?php echo esc_attr($value['id']); ?>"
                                    id="<?php echo esc_attr($value['id']); ?>"
                                    type="<?php echo esc_attr($type); ?>"
                                    style="<?php echo esc_attr($value['css']); ?>"
                                    value="<?php echo esc_attr($option_value); ?>"
                                    class="<?php echo esc_attr($value['class']); ?>"
                                    placeholder="<?php echo esc_attr($placeholder); ?>"
                                    <?php echo esc_attr(implode(' ', $custom_attributes)); ?>
                                    /> <?php echo wp_kses_post($description); ?>
                            </td>
                        </tr><?php
                        break;
                    case 'secret':

                        $is_saved = trim((string) get_option($value['id'], '')) !== '';
                        ?><tr style="vertical-align: top">
                            <th scope="row" class="titledesc">
                                <label for="<?php echo esc_attr($value['id']); ?>"><?php echo esc_html($value['title']); ?></label><?php self::help_icon($help); ?>
                            </th>
                            <td class="forminp forminp-secret">
                                <input
                                    name="<?php echo esc_attr($value['id']); ?>"
                                    id="<?php echo esc_attr($value['id']); ?>"
                                    type="password" dir="ltr"
                                    value=""
                                    autocomplete="new-password"
                                    spellcheck="false"
                                    style="<?php echo esc_attr($value['css']); ?>"
                                    class="<?php echo esc_attr($value['class']); ?>"
                                    placeholder="<?php echo esc_attr($is_saved ? '**********' : ''); ?>"
                                    />
                                <?php if ($is_saved) : ?>
                                    <p class="description hesabfa-p hesabfa-secret-saved">&#10003; <?php esc_html_e('Saved. To change it, enter the new one.', 'hesabfa'); ?></p>
                                <?php endif; ?>
                                <?php echo wp_kses_post($description); ?>
                            </td>
                        </tr><?php
                        break;
                    case 'textarea':
                        $option_value = self::get_option($value['id'], $value['default']);
                        ?><tr style="vertical-align: top">
                            <th scope="row" class="titledesc">
                                <label for="<?php echo esc_attr($value['id']); ?>"><?php echo esc_html($value['title']); ?></label><?php self::help_icon($help); ?>
                                <?php echo esc_html($tip) ?>
                            </th>
                            <td class="forminp forminp-<?php echo esc_html(sanitize_title($value['type'])) ?>">
                                <?php echo esc_html($description); ?>
                                <?php
                                if (isset($value['editor']) && $value['editor'] == 'true') {

                                    echo esc_html(wp_editor($option_value, $value['id']));
                                } else {
                                    ?>
                                    <textarea
                                        name="<?php echo esc_attr($value['id']); ?>"
                                        id="<?php echo esc_attr($value['id']); ?>"
                                        style="<?php echo esc_attr($value['css']); ?>"
                                        class="<?php echo esc_attr($value['class']); ?>"
                                        <?php echo esc_attr(implode(' ', $custom_attributes)); ?>
                                        ><?php echo esc_textarea($option_value); ?></textarea>
                                    <?php } ?>
                            </td>
                        </tr><?php
                        break;
                    case 'select' :
                    case 'multiselect' :
                        $option_value = self::get_option($value['id'], $value['default']);
                        ?><tr style="vertical-align: top">
                            <th scope="row" class="titledesc">
                                <label for="<?php echo esc_attr($value['id']); ?>"><?php echo esc_html($value['title']); ?></label><?php self::help_icon($help); ?>
                                <?php echo esc_html($tip); ?>
                            </th>
                            <td class="forminp forminp-<?php echo esc_html(sanitize_title($value['type'])) ?>">
                                <select
                                    name="<?php echo esc_attr($value['id']); ?><?php if ($value['type'] == 'multiselect') echo '[]'; ?>"
                                    id="<?php echo esc_attr($value['id']); ?>"
                                    style="<?php echo esc_attr($value['css']); ?>"
                                    class="<?php echo esc_attr($value['class']); ?>"
                                    <?php echo esc_attr(implode(' ', $custom_attributes)); ?>
                                    <?php echo ( 'multiselect' == $value['type'] ) ? 'multiple="multiple"' : ''; ?>
                                    >
                                        <?php
                                        foreach ($value['options'] as $key => $val) {
                                            ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php
                                        if (is_array($option_value)) {
                                            selected(in_array($key, $option_value), true);
                                        } else {
                                            selected($option_value, $key);
                                        }
                                        ?>><?php echo esc_html($val) ?></option>
                                                <?php
                                            }
                                            ?>
                                </select> <?php echo esc_html($description); ?>
                            </td>
                        </tr><?php
                        break;
                    case 'radio' :
                        $option_value = self::get_option($value['id'], $value['default']);
                        ?><tr style="vertical-align: top">
                            <th scope="row" class="titledesc">
                                <label for="<?php echo esc_attr($value['id']); ?>"><?php echo esc_html($value['title']); ?></label><?php self::help_icon($help); ?>
                                <?php echo esc_html($tip); ?>
                            </th>
                            <td class="forminp forminp-<?php echo esc_html(sanitize_title($value['type'])) ?>">
                                <fieldset>
                                    <?php echo esc_html($description); ?>
                                    <ul>
                                        <?php
                                        foreach ($value['options'] as $key => $val) {
                                            ?>
                                            <li>
                                                <label><input
                                                        name="<?php echo esc_attr($value['id']); ?>"
                                                        value="<?php echo esc_attr($key); ?>"
                                                        type="radio"
                                                        style="<?php echo esc_attr($value['css']); ?>"
                                                        class="<?php echo esc_attr($value['class']); ?>"
                                                        <?php echo esc_attr(implode(' ', $custom_attributes)); ?>
                                                        <?php checked($key, $option_value); ?>
                                                        /> <?php echo esc_html($val) ?></label>
                                            </li>
                                            <?php
                                        }
                                        ?>
                                    </ul>
                                </fieldset>
                            </td>
                        </tr><?php
                        break;
                    case 'checkbox' :
                        $option_value = self::get_option($value['id'], $value['default']);
                        $visbility_class = array();
                        if (!isset($value['hide_if_checked'])) {
                            $value['hide_if_checked'] = false;
                        }
                        if (!isset($value['show_if_checked'])) {
                            $value['show_if_checked'] = false;
                        }
                        if ('yes' == $value['hide_if_checked'] || 'yes' == $value['show_if_checked']) {
                            $visbility_class[] = 'hidden_option';
                        }
                        if ('option' == $value['hide_if_checked']) {
                            $visbility_class[] = 'hide_options_if_checked';
                        }
                        if ('option' == $value['show_if_checked']) {
                            $visbility_class[] = 'show_options_if_checked';
                        }
                        if (!isset($value['checkboxgroup']) || 'start' == $value['checkboxgroup']) {
                            ?>
                            <tr style="vertical-align: top" class="<?php echo esc_attr(implode(' ', $visbility_class)); ?>">
                                <th scope="row" class="titledesc"><?php echo esc_html($value['title']) ?></th>
                                <td class="forminp forminp-checkbox">
                                    <fieldset>
                                        <?php
                                    } else {
                                        ?>
                                        <fieldset class="<?php echo esc_attr(implode(' ', $visbility_class)); ?>">
                                            <?php
                                        }
                                        if (!empty($value['title'])) {
                                            ?>
                                            <legend class="screen-reader-text"><span><?php echo esc_html($value['title']) ?></span></legend>
                                            <?php
                                        }
                                        ?>
                                        <label for="<?php echo esc_attr($value['id']) ?>">
                                            <input
                                                name="<?php echo esc_attr($value['id']); ?>"
                                                id="<?php echo esc_attr($value['id']); ?>"
                                                type="checkbox"
                                                value="1"
                                                <?php checked($option_value, 'yes'); ?>
                                                <?php echo esc_attr(implode(' ', $custom_attributes)); ?>
                                                /> <?php echo esc_html($description) ?>
                                        </label><?php self::help_icon($help); ?> <?php echo esc_html($tip); ?>
                                        <?php
                                        if (!isset($value['checkboxgroup']) || 'end' == $value['checkboxgroup']) {
                                            ?>
                                        </fieldset>
                                </td>
                            </tr>
                            <?php
                        } else {
                            ?>
                            </fieldset>
                            <?php
                        }
                        break;
                    case 'single_select_page' :
                        $args = array(
                            'name' => $value['id'],
                            'id' => $value['id'],
                            'sort_column' => 'menu_order',
                            'sort_order' => 'ASC',
                            'show_option_none' => ' ',
                            'class' => $value['class'],
                            'echo' => false,
                            'selected' => absint(self::get_option($value['id']))
                        );
                        if (isset($value['args'])) {
                            $args = wp_parse_args($value['args'], $args);
                        }
                        ?><tr style="vertical-align: top" class="single_select_page">
                            <th scope="row" class="titledesc"><?php echo esc_html($value['title']) ?><?php self::help_icon($help); ?> <?php echo esc_html($tip); ?></th>
                            <td class="forminp">
                                <?php
                                echo wp_kses(str_replace(' id=', " data-placeholder='" . esc_attr__('Select a page&hellip;', 'hesabfa') . "' style='" . esc_attr($value['css'] ?? '') . "' class='" . esc_attr($value['class'] ?? '') . "' id=", wp_dropdown_pages($args)), array(
                                    'select' => array('id' => true, 'name' => true, 'class' => true, 'style' => true, 'data-placeholder' => true),
                                    'option' => array('value' => true, 'class' => true, 'selected' => true),
                                ));
                                ?> <?php echo esc_html($description); ?>
                            </td>
                        </tr><?php
                        break;
                    default:
                        break;
                }
            }
        }
    }
    public static function get_option($option_name, $default = '') {

        if (strstr($option_name, '[')) {
            parse_str($option_name, $option_array);
            $option_name = current(array_keys($option_array));
            $option_values = get_option($option_name, '');
            $key = key($option_array[$option_name]);
            if (isset($option_values[$key])) {
                $option_value = $option_values[$key];
            } else {
                $option_value = null;
            }
        } else {
            $option_value = get_option($option_name, null);
        }
        if (is_array($option_value)) {
            $option_value = array_map('stripslashes', array_filter($option_value, 'is_scalar'));
        } elseif (is_scalar($option_value)) {
            $option_value = stripslashes((string) $option_value);
            if ($option_value === '' && !empty($default)) {
                $option_value = null;
            }
        }
        return is_scalar($option_value) || is_array($option_value) ? $option_value : $default;
    }
    public static function save_fields($options) {
        if (empty($_POST)) return false;

        if (!current_user_can('manage_woocommerce') || !isset($_POST['hesabfa_api_nonce']) || !is_string($_POST['hesabfa_api_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hesabfa_api_nonce'])), 'hesabfa_api_nonce')) {
			wp_die(esc_html__('Security check failed', 'hesabfa'));
		}

        $update_options = array();
        foreach ($options as $value) {
            if (!isset($value['id']) || !isset($value['type']) || in_array($value['type'], array('title', 'sectionend'), true)) {
                continue;
            }

            if (strstr($value['id'], '[')) {
                parse_str($value['id'], $option_name_array);
                $option_name = current(array_keys($option_name_array));
                $setting_name = key($option_name_array[$option_name]);
                $option_value = isset($_POST[$option_name][$setting_name]) ? map_deep(wp_unslash($_POST[$option_name][$setting_name]), 'sanitize_text_field') : null;
            } else {
                $option_name = $value['id'];
                $setting_name = '';
                $option_value = isset($_POST[$value['id']]) ? map_deep(wp_unslash($_POST[$value['id']]), 'sanitize_text_field') : null;
            }
            $type = sanitize_title($value['type']);
            if ($type === 'multiselect') {
                if (!is_array($option_value)) {
                    continue;
                }
                $option_value = array_values(array_intersect(array_filter($option_value, 'is_string'), array_keys($value['options'])));
            } elseif (is_array($option_value)) {
                continue;
            } elseif (in_array($type, array('select', 'radio'), true)
                && (!is_string($option_value) || !array_key_exists($option_value, $value['options']))) {
                continue;
            }
            switch ($type) {
                case 'checkbox' :
                    $option_value = is_null($option_value) ? 'no' : 'yes';
                    break;
                case 'textarea' :
                    $option_value = wp_kses_post(trim((string) $option_value));
                    break;
                case 'text' :
                case 'email':
                case 'number':
                case 'select' :
                case 'color' :
                case 'password' :
                case 'radio' :
                    $option_value = $option_value;
                    break;
                case 'secret' :

                    $option_value = is_null($option_value) ? null : trim((string) $option_value);
                    if ($option_value === '') {
                        $option_value = null;
                    }
                    break;
                default :
                    break;
            }
            if (!is_null($option_value)) {
                if ($option_name && $setting_name) {
                    if (!isset($update_options[$option_name])) {
                        $update_options[$option_name] = get_option($option_name, array());
                    }
                    if (!is_array($update_options[$option_name])) {
                        $update_options[$option_name] = array();
                    }
                    $update_options[$option_name][$setting_name] = $option_value;
                } else {
                    $update_options[$option_name] = $option_value;
                }
            }
        }
        if (isset($update_options['hesabfa_invoice_freight'])) {
            $update_options += ['hesabfa_invoice_status' => 0, 'hesabfa_invoice_return_status' => 0];
        }
        foreach ($update_options as $name => $value) {
            update_option($name, wc_clean($value));
        }
        echo '<div class="notice notice-success is-dismissible"><p class="hesabfa-p">' . esc_html__( 'Settings were saved successfully.', 'hesabfa' ) . '</p></div>';
        return true;
    }

    public static function help_icon($text): void {
        $text = trim((string) $text);
        if ($text === '') {
            return;
        }
        echo '<span class="hesabfa-help" tabindex="0" aria-label="' . esc_attr($text) . '">'
            . '<span class="hesabfa-help-icon" aria-hidden="true">?</span>'
            . '<span class="hesabfa-help-box" role="tooltip" aria-hidden="true">' . esc_html($text) . '</span>'
            . '</span>';
    }
    public static function card_start($title = '') {
        echo '<div class="hesabfa-card hesabfa-f">';
        if (!empty($title)) {
            echo '<h2 class="hesabfa-card-title">' . esc_html($title) . '</h2>';
        }
    }
    public static function card_end() {
        echo '</div>';
    }
    public static function tips($items, $title = '') {
        if (empty($items)) {
            return;
        }
        if ($title === '') {
            $title = __('Important notes', 'hesabfa');
        }
        echo '<div class="hesabfa-tips">';
        echo '<span class="hesabfa-tips-title">' . esc_html($title) . '</span>';
        echo '<ul>';
        foreach ($items as $item) {
            echo '<li>' . esc_html($item) . '</li>';
        }
        echo '</ul>';
        echo '</div>';
    }
    public static function notice($message, $type = 'success') {
        $class = 'notice-' . sanitize_html_class($type);
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p class="hesabfa-p">' . esc_html($message) . '</p></div>';
    }
    public static function setup_tips($items, $title) {
        echo '<details class="hesabfa-setup-tips">';
        echo '<summary>' . esc_html($title) . '</summary><ul>';
        foreach ($items as $item) {
            echo '<li>' . wp_kses_post($item) . '</li>';
        }
        echo '</ul></details>';
    }
    public static function stat_grid($pairs) {
        echo '<div class="hesabfa-stats">';
        foreach ($pairs as $pair) {
            list($label, $value) = $pair;
            echo '<div class="hesabfa-stat">';
            echo '<span class="hesabfa-stat-label">' . esc_html($label) . '</span>';
            echo '<span class="hesabfa-stat-value">' . esc_html($value) . '</span>';
            echo '</div>';
        }
        echo '</div>';
    }
    public static function action_card($card_title, $form_id, $action_url, $button_id, $button_label, $desc, $progress_id = '', $tips_items = array(), $extra_fields_html = '', $button_disabled = false, $extra_after_progress_html = '') {
        self::card_start($card_title);
        echo '<form id="' . esc_attr($form_id) . '" autocomplete="off" action="' . esc_url($action_url) . '" method="post">';
        echo '<p class="hesabfa-action-desc">' . esc_html($desc) . '</p>';
        echo wp_kses($extra_fields_html, array(
            'input' => array('type' => true, 'aria-label' => true, 'id' => true, 'name' => true, 'value' => true, 'class' => true),
        ));
        $type = in_array($form_id, ['hesabfa_export_products', 'hesabfa_export_products_opening_quantity'], true) ? 'button' : 'submit';
        echo '<button type="' . esc_attr($type) . '" class="button button-primary hesabfa-f" id="' . esc_attr($button_id) . '" name="' . esc_attr($button_id) . '"' . ($button_disabled ? ' disabled' : '') . '>' . esc_html($button_label) . '</button>';
        if ($button_disabled && $form_id === 'hesabfa_sync_products') {
            echo ' <a href="' . esc_url(admin_url('admin.php?page=hesabfa-option&tab=catalog')) . '">' . esc_html__('Enable price or stock updates in product settings', 'hesabfa') . '</a>';
        }
        if ($progress_id !== '') {
            echo '<div class="hesabfa-progress" id="' . esc_attr($progress_id) . 'Progress">';
            echo '<div class="hesabfa-progress-bar" id="' . esc_attr($progress_id) . 'ProgressBar" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>';
            echo '</div>';
            if ($form_id === 'hesabfa_export_products') {
                echo '<p id="exportProductsStatus" role="status" hidden></p>';
            } elseif ($form_id === 'hesabfa_export_products_opening_quantity') {
                echo '<p id="exportProductsOpeningQuantityStatus" role="status" hidden></p>';
            }
        }
        echo wp_kses_post($extra_after_progress_html);
        if (!empty($tips_items)) {
            self::tips($tips_items);
        }
        echo '</form>';
        self::card_end();
    }
}

hesabfa_Html_output::init();
