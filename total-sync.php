<?php
/**
 * Plugin Name: Abstracta WooSync Ultimate v4.3.1
 * Plugin URI: https://abstracta.digital
 * Description: v4.3.1 - Global Attribute Matcher + Auto-Cleanup (Mirroring). Vincula atributos y oculta productos eliminados en origen.
 * Version: 4.3.1
 * Author: abstracta.digital
 */

if (!defined('ABSPATH')) exit;

class AbstractaWooSync {

    private $option_name = 'abs_woosync_settings';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'settings_init']);
        add_action('wp_ajax_abs_sync_start', [$this, 'ajax_start_sync']);
        add_action('wp_ajax_abs_sync_process', [$this, 'ajax_process_batch']);
        add_filter('cron_schedules', [$this, 'add_custom_cron_intervals']);
        add_action('abs_woosync_cron_event', [$this, 'execute_scheduled_sync']);
    }

    public function add_admin_menu() {
        add_menu_page('Abstracta Sync', 'Abstracta Sync', 'manage_options', 'abs-woosync', [$this, 'settings_page'], 'dashicons-update-alt', 56);
    }

    public function settings_init() {
        register_setting('absWooSyncGroup', $this->option_name, [$this, 'handle_settings_save']);
        add_settings_section('abs_main', 'Conexión Universal v4.3.1', null, 'abs-woosync');
        add_settings_field('api_url', 'URL Origen', [$this, 'render_input'], 'abs-woosync', 'abs_main', ['id' => 'api_url']);
        add_settings_field('consumer_key', 'Consumer Key', [$this, 'render_input'], 'abs-woosync', 'abs_main', ['id' => 'consumer_key']);
        add_settings_field('consumer_secret', 'Consumer Secret', [$this, 'render_input'], 'abs-woosync', 'abs_main', ['id' => 'consumer_secret']);
        add_settings_section('abs_auto', 'Automatización y Estados', null, 'abs-woosync');
        add_settings_field('sync_interval', 'Frecuencia Cron', [$this, 'render_interval_select'], 'abs-woosync', 'abs_auto');
        add_settings_field('sync_status', 'Estados a importar', [$this, 'render_status_checkboxes'], 'abs-woosync', 'abs_auto');
        add_settings_field('product_limit', 'Límite (Batch)', [$this, 'render_input'], 'abs-woosync', 'abs_auto', ['id' => 'product_limit', 'type' => 'number']);
    }

    public function render_input($args) {
        $options = get_option($this->option_name);
        $val = isset($options[$args['id']]) ? esc_attr($options[$args['id']]) : '';
        echo "<input type='".($args['type'] ?? 'text')."' name='{$this->option_name}[{$args['id']}]' value='$val' class='regular-text'>";
    }

    public function render_interval_select() {
        $options = get_option($this->option_name);
        $current = $options['sync_interval'] ?? 'none';
        $intervals = ['none' => 'Desactivado', 'hourly' => 'Cada hora', 'twicedaily' => 'Cada 12 horas', 'daily' => 'Diario'];
        echo "<select name='{$this->option_name}[sync_interval]'>";
        foreach ($intervals as $k => $v) { echo "<option value='$k' ".selected($current, $k, false).">$v</option>"; }
        echo "</select>";
    }

    public function render_status_checkboxes() {
        $options = get_option($this->option_name);
        $current = isset($options['sync_status']) ? (array)$options['sync_status'] : ['publish'];
        foreach (['publish' => 'Publicado', 'draft' => 'Borrador'] as $s => $l) {
            $ch = in_array($s, $current) ? 'checked' : '';
            echo "<label style='margin-right:15px;'><input type='checkbox' name='{$this->option_name}[sync_status][]' value='$s' $ch> $l</label>";
        }
    }

    public function settings_page() {
        $last = get_option('abs_last_sync_date', 'Nunca');
        ?>
        <div class="wrap">
            <h1>Abstracta Universal Sync <small>v4.3.1 (Mirroring Activo)</small></h1>
            <div style="background:#fff; padding:20px; border-left:4px solid #2271b1; box-shadow:0 1px 2px rgba(0,0,0,0.1); margin-bottom:20px;">
                <p>Última ejecución: <strong><?php echo $last; ?></strong></p>
                <div id="abs-progress" style="display:none; background:#eee; height:20px; margin:10px 0;"><div id="abs-bar" style="background:#2271b1; width:0%; height:100%;"></div></div>
                <button id="abs-start" class="button button-primary">Lanzar Sincronización Completa</button>
                <div id="abs-console" style="margin-top:15px; background:#1e1e1e; color:#0f0; padding:12px; font-family:monospace; font-size:11px; height:150px; overflow-y:auto; display:none;"></div>
            </div>
            <form action='options.php' method='post'><?php settings_fields('absWooSyncGroup'); do_settings_sections('abs-woosync'); submit_button(); ?></form>
            <p style="text-align:center; color:#999;">Developed by <a href="https://abstracta.digital" target="_blank" style="color:#999;">abstracta.digital</a></p>
        </div>
        <script>
        jQuery(document).ready(function($) {
            function log(m) { $('#abs-console').show().append('<div>> '+m+'</div>').scrollTop($('#abs-console')[0].scrollHeight); }
            $('#abs-start').on('click', function() {
                const btn = $(this); btn.prop('disabled', true).text('Procesando...');
                $('#abs-progress').show();
                log('Iniciando v4.3.1 - Modo Mirroring: Se ocultarán productos eliminados en origen.');
                $.post(ajaxurl, { action: 'abs_sync_start' }, function(res) {
                    if (res.success) { process(res.data.total_pages, 1, []); }
                });
            });
            function process(total, current, all_synced) {
                $('#abs-bar').css('width', (current/total)*100 + '%');
                $.post(ajaxurl, { action: 'abs_sync_process', page: current }, function(res) {
                    let updated_list = all_synced.concat(res.data.synced_ids || []);
                    if (current < total) {
                        process(total, current + 1, updated_list);
                    } else {
                        log('Sincronización de productos terminada. Ejecutando limpieza de huérfanos...');
                        // Al terminar las páginas, ejecutamos una última llamada para la limpieza enviando todos los IDs que sí existen
                        $.post(ajaxurl, { action: 'abs_sync_process', cleanup: 1, synced_ids: updated_list }, function() {
                            log('Finalizado. Catálogo espejado y términos casados correctamente.'); 
                            $('#abs-start').prop('disabled', false).text('Lanzar Sincronización Completa');
                        });
                    }
                });
            }
        });
        </script>
        <?php
    }

    // --- LOGICA WP-CRON ---
    public function handle_settings_save($input) {
        if (isset($input['sync_interval'])) {
            wp_clear_scheduled_hook('abs_woosync_cron_event');
            if ($input['sync_interval'] !== 'none') { wp_schedule_event(time(), $input['sync_interval'], 'abs_woosync_cron_event'); }
        }
        return $input;
    }

    public function add_custom_cron_intervals($s) {
        $s['hourly'] = ['interval' => 3600, 'display' => 'Cada hora'];
        return $s;
    }

    public function execute_scheduled_sync() {
        $opts = get_option($this->option_name);
        $pages = ceil((intval($opts['product_limit']) ?: 100) / 100);
        $all_synced_ids = [];
        
        for ($i = 1; $i <= $pages; $i++) { 
            $synced_batch = $this->run_core_sync($i);
            if(is_array($synced_batch)) $all_synced_ids = array_merge($all_synced_ids, $synced_batch);
        }

        $this->cleanup_orphans($all_synced_ids);
        update_option('abs_last_sync_date', current_time('mysql'));
    }

    public function ajax_start_sync() {
        $opts = get_option($this->option_name);
        $limit = intval($opts['product_limit']) ?: 100;
        wp_send_json_success(['total_pages' => ceil($limit / 100)]);
    }

    public function ajax_process_batch() {
        // Si es la llamada de limpieza final
        if (isset($_POST['cleanup']) && isset($_POST['synced_ids'])) {
            $this->cleanup_orphans($_POST['synced_ids']);
            wp_send_json_success(['status' => 'cleaned']);
            return;
        }

        $synced_ids = $this->run_core_sync(intval($_POST['page']));
        update_option('abs_last_sync_date', current_time('mysql'));
        wp_send_json_success(['synced_ids' => $synced_ids]);
    }

    private function run_core_sync($page) {
        $opts = get_option($this->option_name);
        $auth = 'Basic ' . base64_encode($opts['consumer_key'] . ':' . $opts['consumer_secret']);
        $statuses = isset($opts['sync_status']) ? (array)$opts['sync_status'] : ['publish'];
        $processed_ids = [];

        foreach ($statuses as $st) {
            $url = add_query_arg(['per_page' => 100, 'page' => $page, 'status' => $st], rtrim($opts['api_url'], '/') . '/wp-json/wc/v3/products');
            $res = wp_remote_get($url, ['timeout' => 60, 'sslverify' => false, 'headers' => ['Authorization' => $auth]]);
            if (is_wp_error($res)) continue;
            $items = json_decode(wp_remote_retrieve_body($res), true);
            if (is_array($items)) { 
                foreach ($items as $item) {
                    $pid = $this->sync_product($item);
                    if ($pid) $processed_ids[] = $pid;
                }
            }
        }
        return $processed_ids;
    }

    private function cleanup_orphans($synced_ids) {
        global $wpdb;
        if (empty($synced_ids)) return;

        // Buscamos todos los productos en nuestra web que tengan un _source_id (que vinieron del importador)
        $existing_local_ids = $wpdb->get_col("SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_source_id'");
        
        // Aquellos que están en la web pero NO llegaron en esta sincronización
        $orphans = array_diff($existing_local_ids, $synced_ids);

        foreach ($orphans as $orphan_id) {
            // Pasamos a borrador por seguridad para que no aparezcan en la web
            wp_update_post([
                'ID' => $orphan_id,
                'post_status' => 'draft'
            ]);
        }
    }

    private function sync_product($item) {
        global $wpdb;
        $source_id = $item['id'];
        $sku = $item['sku'] ?? '';
        
        $pid = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_source_id' AND meta_value = %s", $source_id));
        if (!$pid && $sku) $pid = wc_get_product_id_by_sku($sku);

        $product = $pid ? wc_get_product($pid) : new WC_Product_Simple();
        $product->set_props([
            'name' => $item['name'], 'description' => $item['description'],
            'short_description' => $item['short_description'], 'sku' => $sku,
            'regular_price' => $item['regular_price'], 'sale_price' => $item['sale_price'],
            'stock_quantity' => $item['stock_quantity'], 'manage_stock' => $item['manage_stock'],
            'status' => $item['status'],
        ]);
        $new_id = $product->save();
        update_post_meta($new_id, '_source_id', $source_id);

        // --- MAPEO DE METADATOS ESPEJO ---
        if (!empty($item['meta_data'])) {
            foreach ($item['meta_data'] as $m) {
                update_post_meta($new_id, $m['key'], $m['value']);
                update_post_meta($new_id, ltrim($m['key'], '_'), $m['value']);
            }
        }

        // --- SOLUCIÓN V4.3: VINCULACIÓN CON ATRIBUTOS GLOBALES (pa_...) ---
        if (!empty($item['attributes'])) {
            $final_attributes = [];
            foreach ($item['attributes'] as $attr_data) {
                $name = $attr_data['name'];
                $options = $attr_data['options'];
                $taxonomy = wc_attribute_taxonomy_name($name);

                $attribute = new WC_Product_Attribute();
                
                if (taxonomy_exists($taxonomy)) {
                    $term_ids = [];
                    foreach ($options as $option) {
                        $term = get_term_by('name', $option, $taxonomy);
                        if (!$term) {
                            $new_term = wp_insert_term($option, $taxonomy);
                            if (!is_wp_error($new_term)) $term_ids[] = $new_term['term_id'];
                        } else {
                            $term_ids[] = $term->term_id;
                        }
                    }
                    $attribute->set_id(wc_attribute_taxonomy_id_by_name($taxonomy));
                    $attribute->set_name($taxonomy);
                    $attribute->set_options($term_ids);
                } else {
                    $attribute->set_name($name);
                    $attribute->set_options($options);
                }

                $attribute->set_visible(true);
                $attribute->set_variation(false);
                $final_attributes[] = $attribute;

                $slug = sanitize_title($name);
                $val_string = implode(', ', $options);
                update_post_meta($new_id, $slug, $val_string);
                update_post_meta($new_id, str_replace('-', '_', $slug), $val_string);
            }
            $product->set_attributes($final_attributes);
        }

        // --- TAXONOMÍAS ---
        foreach (['product_cat' => 'categories', 'product_tag' => 'tags'] as $tax => $key) {
            if (!empty($item[$key])) {
                $ids = [];
                foreach ($item[$key] as $t_d) {
                    $t = get_term_by('name', $t_d['name'], $tax);
                    if ($t) $ids[] = (int)$t->term_id;
                    else {
                        $nt = wp_insert_term($t_d['name'], $tax);
                        if (!is_wp_error($nt)) $ids[] = (int)$nt['term_id'];
                    }
                }
                wp_set_object_terms($new_id, $ids, $tax);
            }
        }
        $product->save();

        // --- IMÁGENES ---
        if (!empty($item['images'])) {
            require_once(ABSPATH . 'wp-admin/includes/media.php');
            require_once(ABSPATH . 'wp-admin/includes/file.php');
            require_once(ABSPATH . 'wp-admin/includes/image.php');
            $gallery = [];
            foreach ($item['images'] as $idx => $img) {
                $att_id = $this->sideload_image($img['src'], $new_id);
                if ($att_id) {
                    if ($idx === 0) set_post_thumbnail($new_id, $att_id);
                    else $gallery[] = $att_id;
                }
            }
            update_post_meta($new_id, '_product_image_gallery', implode(',', $gallery));
        }

        return $new_id; // Devolvemos el ID para el seguimiento de la limpieza
    }

    private function sideload_image($url, $post_id) {
        $name = basename(current(explode('?', $url)));
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s", "%$name%"));
        return $id ?: media_sideload_image($url, $post_id, null, 'id');
    }
}
new AbstractaWooSync();