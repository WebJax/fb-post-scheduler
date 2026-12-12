<?php
/**
 * Database Helper Functions
 * 
 * Provides functions for interacting with the Facebook Post Scheduler database table
 */

// Hvis denne fil kaldes direkte, så afbryd
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Henter tabel navn for planlagte opslag
 * 
 * @return string Tabelnavnet med WordPress prefix
 */
function fb_post_scheduler_get_table_name() {
    global $wpdb;
    return $wpdb->prefix . 'fb_scheduled_posts';
}

/**
 * Om et opslagsindeks allerede har en række i databasen.
 *
 * @param int $post_id    WordPress-indlægget.
 * @param int $post_index Indeks i _fb_posts.
 */
function fb_post_scheduler_post_index_is_taken(int $post_id, int $post_index): bool {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $id = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$table_name} WHERE post_id = %d AND post_index = %d",
        $post_id,
        $post_index
    ));

    return $id !== null;
}

/**
 * Næste ledige indeks. Tomme standardrækker genbruges, så editoren ikke får et ekstra tomt slot.
 *
 * @param int $post_id WordPress-indlægget.
 */
function fb_post_scheduler_allocate_post_index(int $post_id): int {
    $fb_posts = get_post_meta($post_id, '_fb_posts', true);

    if (is_array($fb_posts)) {
        foreach ($fb_posts as $key => $slot) {
            $index = absint($key);
            if (fb_post_scheduler_editor_slot_is_placeholder($slot) && !fb_post_scheduler_post_index_is_taken($post_id, $index)) {
                return $index;
            }
        }
    }

    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $max_db = $wpdb->get_var($wpdb->prepare(
        "SELECT MAX(post_index) FROM {$table_name} WHERE post_id = %d",
        $post_id
    ));
    $max = is_numeric($max_db) ? (int) $max_db : -1;

    if (is_array($fb_posts)) {
        foreach (array_keys($fb_posts) as $key) {
            $max = max($max, (int) $key);
        }
    }

    return $max + 1;
}

/**
 * Indsæt eller opdater et planlagt opslag i databasen
 *
 * @param int $post_id ID på det oprindelige WordPress indlæg
 * @param array $fb_post Data for Facebook-opslaget
 * @param int $post_index Indeks for opslaget i tilfælde af flere FB opslag for samme post
 * @return int|false ID på det indsatte/opdaterede post eller false ved fejl
 */
function fb_post_scheduler_save_scheduled_post($post_id, $fb_post, $post_index) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    
    // Tjek om opslaget allerede findes i databasen
    $existing_record = $wpdb->get_row($wpdb->prepare(
        "SELECT id FROM $table_name 
         WHERE post_id = %d AND post_index = %d",
        $post_id, $post_index
    ));
    
    $schedule_date = isset($fb_post['date']) ? $fb_post['date'] : '';
    $message = isset($fb_post['text']) ? $fb_post['text'] : '';
    $image_id = isset($fb_post['image_id']) ? intval($fb_post['image_id']) : 0;
    $post_title = get_the_title($post_id);
    
    $data = array(
        'post_id' => $post_id,
        'message' => $message,
        'status' => 'scheduled', // Default status er 'scheduled'
        'created_at' => current_time('mysql'),
        'scheduled_time' => $schedule_date,
        'post_index' => $post_index,
        'image_id' => $image_id,
        'post_title' => $post_title
    );
    
    $formats = array(
        '%d',  // post_id
        '%s',  // message
        '%s',  // status
        '%s',  // created_at
        '%s',  // scheduled_time
        '%d',  // post_index
        '%d',  // image_id
        '%s'   // post_title
    );
    
    if ($existing_record) {
        // Opdater eksisterende post
        $where = array('id' => $existing_record->id);
        $where_format = array('%d');
        $result = $wpdb->update($table_name, $data, $where, $formats, $where_format);
        
        if ($result !== false) {
            return $existing_record->id;
        }
        return false;
    } else {
        // Indsæt ny post
        $result = $wpdb->insert($table_name, $data, $formats);
        
        if ($result !== false) {
            return $wpdb->insert_id;
        }
        return false;
    }
}

/**
 * Slet alle planlagte opslag for en bestemt post
 * 
 * @param int $post_id ID på det oprindelige WordPress indlæg
 * @return int|false Antal slettede rækker eller false ved fejl
 */
function fb_post_scheduler_delete_scheduled_posts($post_id) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    
    return $wpdb->delete(
        $table_name,
        array('post_id' => $post_id),
        array('%d')
    );
}

/**
 * Antal planlagte opslag hvis post_id er en WordPress-revision.
 *
 * @return int
 */
function fb_post_scheduler_count_scheduled_revision_posts() {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $posts_table = $wpdb->posts;

    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table_name} sp
         INNER JOIN {$posts_table} p ON p.ID = sp.post_id
         WHERE p.post_type = %s AND sp.status = %s",
        'revision',
        'scheduled'
    ));
}

/**
 * WordPress-indlægget et opslag hører til.
 *
 * Revisioner peger på forældreindlægget, så link og type matcher siden, indlægget eller begivenheden.
 *
 * @param int $post_id WordPress post ID, evt. en revision.
 * @return int
 */
function fb_post_scheduler_get_source_post_id($post_id) {
    $post_id = absint($post_id);
    $parent_id = wp_is_post_revision($post_id);
    if ($parent_id) {
        return (int) $parent_id;
    }

    return $post_id;
}

/**
 * Visningsnavn for den WP-post et planlagt opslag er knyttet til.
 *
 * Revisioner vises som forældreindlæggets type.
 *
 * @param int $post_id WordPress post ID
 * @return string
 */
function fb_post_scheduler_get_linked_post_type_label($post_id) {
    $post_id = fb_post_scheduler_get_source_post_id($post_id);

    $post_type = get_post_type($post_id);
    if (!$post_type) {
        return __('Ukendt', 'fb-post-scheduler');
    }

    $post_type_obj = get_post_type_object($post_type);
    if ($post_type_obj && !empty($post_type_obj->labels->singular_name)) {
        return $post_type_obj->labels->singular_name;
    }

    return $post_type;
}

/**
 * Slet planlagte opslag knyttet til revisioner (ikke postede).
 *
 * @return int Antal slettede rækker
 */
function fb_post_scheduler_delete_scheduled_revision_posts() {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $posts_table = $wpdb->posts;

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT sp.id, sp.post_id FROM {$table_name} sp
         INNER JOIN {$posts_table} p ON p.ID = sp.post_id
         WHERE p.post_type = %s AND sp.status = %s",
        'revision',
        'scheduled'
    ));

    if (empty($rows)) {
        return 0;
    }

    $deleted = 0;
    $revision_ids = array();

    foreach ($rows as $row) {
        $row_id = absint($row->id);
        $revision_id = absint($row->post_id);
        if (!$row_id) {
            continue;
        }

        $result = $wpdb->delete($table_name, array('id' => $row_id), array('%d'));
        if ($result) {
            $deleted += (int) $result;
            if ($revision_id) {
                $revision_ids[$revision_id] = $revision_id;
            }
        }
    }

    foreach ($revision_ids as $revision_id) {
        delete_post_meta($revision_id, '_fb_posts');
        delete_post_meta($revision_id, '_fb_post_enabled');
    }

    if ($deleted) {
        fb_post_scheduler_log('Slettede ' . $deleted . ' planlagte opslag knyttet til revisioner');
    }

    return $deleted;
}

/**
 * Slet valgte rækker fra admin-listerne (planlagt eller postet).
 *
 * @param int[]  $ids   Række-ID'er i fb_scheduled_posts
 * @param string $scope 'scheduled' eller 'posted'
 * @return int Antal slettede rækker
 */
function fb_post_scheduler_bulk_delete_list_rows($ids, $scope) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $scope = ($scope === 'posted') ? 'posted' : 'scheduled';
    $ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));

    if (empty($ids)) {
        return 0;
    }

    $deleted = 0;
    $posted_indexes = array();

    foreach ($ids as $id) {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, post_id, post_index, status FROM {$table_name} WHERE id = %d",
            $id
        ));

        if (!$row || $row->status !== $scope) {
            continue;
        }

        $result = $wpdb->delete($table_name, array('id' => $id), array('%d'));
        if (!$result) {
            continue;
        }

        $deleted++;

        if ($scope === 'scheduled') {
            $scheduled_times = get_post_meta($row->post_id, '_fb_scheduled_times', true);
            if (is_array($scheduled_times) && isset($scheduled_times[$row->post_index])) {
                unset($scheduled_times[$row->post_index]);
                update_post_meta($row->post_id, '_fb_scheduled_times', $scheduled_times);
            }
        } else {
            $posted_indexes[(int) $row->post_id][] = (int) $row->post_index;
        }
    }

    foreach ($posted_indexes as $post_id => $indexes) {
        rsort($indexes, SORT_NUMERIC);
        $fb_posts = get_post_meta($post_id, '_fb_posts', true);
        if (!is_array($fb_posts)) {
            continue;
        }

        foreach ($indexes as $index) {
            if (isset($fb_posts[$index])) {
                array_splice($fb_posts, $index, 1);
            }
        }

        $fb_posts = array_values($fb_posts);
        if (empty($fb_posts)) {
            delete_post_meta($post_id, '_fb_posts');
            delete_post_meta($post_id, '_fb_post_enabled');
        } else {
            update_post_meta($post_id, '_fb_posts', $fb_posts);
        }
    }

    return $deleted;
}

/**
 * Slet et specifikt planlagt opslag baseret på post ID og index
 * 
 * @param int $post_id ID på det oprindelige WordPress indlæg
 * @param int $post_index Indeks for opslaget i tilfælde af flere FB opslag for samme post
 * @return int|false Antal slettede rækker eller false ved fejl
 */
function fb_post_scheduler_delete_scheduled_post($post_id, $post_index) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    
    return $wpdb->delete(
        $table_name,
        array(
            'post_id' => $post_id,
            'post_index' => $post_index
        ),
        array('%d', '%d')
    );
}

/**
 * Slet et fejlet opslag fra tabellen og fra indholdets Facebook-meta.
 *
 * Andre opslag på samme indhold bliver stående, også deres indeks.
 *
 * @param int $post_id    WordPress post ID.
 * @param int $post_index Indeks i _fb_posts.
 * @return true|WP_Error
 */
function fb_post_scheduler_delete_failed_post($post_id, $post_index) {
    global $wpdb;

    $post_id = absint($post_id);
    $post_index = absint($post_index);
    if (!$post_id) {
        return new WP_Error(
            'fb_delete_missing',
            __('Kunne ikke finde opslaget.', 'fb-post-scheduler')
        );
    }

    $table_name = fb_post_scheduler_get_table_name();
    $deleted = $wpdb->delete(
        $table_name,
        array(
            'post_id' => $post_id,
            'post_index' => $post_index,
            'status' => 'error',
        ),
        array('%d', '%d', '%s')
    );

    if (!$deleted) {
        return new WP_Error(
            'fb_delete_missing',
            __('Opslaget findes ikke længere, eller det er ikke et fejlet opslag.', 'fb-post-scheduler')
        );
    }

    $fb_posts = get_post_meta($post_id, '_fb_posts', true);
    if (is_array($fb_posts) && isset($fb_posts[$post_index]) && is_array($fb_posts[$post_index])) {
        $status = isset($fb_posts[$post_index]['status']) ? (string) $fb_posts[$post_index]['status'] : '';
        if ($status !== 'posted') {
            unset($fb_posts[$post_index]);
        }

        if ($fb_posts === array()) {
            delete_post_meta($post_id, '_fb_posts');
        } else {
            update_post_meta($post_id, '_fb_posts', $fb_posts);
        }
    }

    fb_post_scheduler_remove_scheduled_time($post_id, $post_index);

    $remaining = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table_name} WHERE post_id = %d AND status IN (%s, %s, %s)",
        $post_id,
        'scheduled',
        'posting',
        'error'
    ));
    if ($remaining < 1) {
        delete_post_meta($post_id, '_fb_post_enabled');
    }

    fb_post_scheduler_log('Slettede fejlet Facebook-opslag #' . ($post_index + 1), $post_id);

    return true;
}

/**
 * Fjern et tidsstempel for et opslag. Meta-nøglen slettes, når listen er tom.
 *
 * @param int $post_id    WordPress post ID.
 * @param int $post_index Indeks i _fb_scheduled_times.
 */
function fb_post_scheduler_remove_scheduled_time($post_id, $post_index) {
    $scheduled_times = get_post_meta($post_id, '_fb_scheduled_times', true);
    if (!is_array($scheduled_times) || !array_key_exists($post_index, $scheduled_times)) {
        return;
    }

    unset($scheduled_times[$post_index]);
    if ($scheduled_times === array()) {
        delete_post_meta($post_id, '_fb_scheduled_times');
        return;
    }

    update_post_meta($post_id, '_fb_scheduled_times', $scheduled_times);
}

/**
 * Hent alle planlagte opslag for et bestemt tidsrum
 * 
 * @param string $start_date Start dato i Y-m-d H:i:s format
 * @param string $end_date Slut dato i Y-m-d H:i:s format
 * @return array Planlagte opslag
 */
function fb_post_scheduler_get_scheduled_posts($start_date, $end_date) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table_name 
         WHERE scheduled_time BETWEEN %s AND %s
         ORDER BY scheduled_time ASC",
        $start_date, $end_date
    ));
}

/**
 * Opdater status for et opslag
 * 
 * @param int $id ID på det planlagte opslag i tabellen
 * @param string $status Ny status ('scheduled', 'posting', 'posted', 'error')
 * @param string $fb_post_id Optional Facebook post ID hvis status er 'posted'
 * @return int|false Antal opdaterede rækker eller false ved fejl
 */
function fb_post_scheduler_update_status($id, $status, $fb_post_id = '') {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    
    $data = array('status' => $status);
    $formats = array('%s');
    
    if ($status === 'posted' && !empty($fb_post_id)) {
        $data['fb_post_id'] = $fb_post_id;
        $formats[] = '%s';
    }
    
    return $wpdb->update(
        $table_name,
        $data,
        array('id' => $id),
        $formats,
        array('%d')
    );
}

/**
 * Migrerer eksisterende planlagte opslag fra custom post type til database
 * 
 * @return array Resultater af migreringen
 */
function fb_post_scheduler_migrate_from_post_type() {
    $results = array(
        'success' => 0,
        'failed' => 0,
        'total' => 0
    );
    
    // Hent alle eksisterende opslag fra custom post type
    $existing_posts = get_posts(array(
        'post_type' => 'fb_scheduled_post',
        'posts_per_page' => -1,
        'post_status' => 'any'
    ));
    
    $results['total'] = count($existing_posts);
    
    if (empty($existing_posts)) {
        return $results;
    }
    
    // Overfør hver post til databasen
    foreach ($existing_posts as $post) {
        $linked_post_id = get_post_meta($post->ID, '_fb_linked_post_id', true);
        $post_index = get_post_meta($post->ID, '_fb_post_index', true);
        $scheduled_time = get_post_meta($post->ID, '_fb_post_datetime', true);
        $image_id = get_post_meta($post->ID, '_fb_post_image_id', true);
        
        if (!$linked_post_id || !$scheduled_time) {
            $results['failed']++;
            continue;
        }
        
        // Lav et FB post array til at sende til save_scheduled_post
        $fb_post = array(
            'text' => $post->post_content,
            'date' => $scheduled_time,
            'image_id' => $image_id ? $image_id : 0
        );
        
        // Gem i databasen
        $saved_id = fb_post_scheduler_save_scheduled_post($linked_post_id, $fb_post, $post_index ? $post_index : 0);
        
        if ($saved_id) {
            $results['success']++;
            // Slet den gamle post for at undgå duplikater
            wp_delete_post($post->ID, true);
        } else {
            $results['failed']++;
        }
    }
    
    return $results;
}

/**
 * Planlagte Facebook-opslag for ét indlæg, også når post meta mangler.
 *
 * @param int $post_id WordPress-indlægget.
 * @return object[]
 */
function fb_post_scheduler_get_scheduled_rows_for_post($post_id) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$table_name} WHERE post_id = %d ORDER BY post_index ASC, scheduled_time ASC",
        absint($post_id)
    ));

    return is_array($rows) ? $rows : array();
}

/**
 * Om et meta-slot er den tomme standardrække og ikke et rigtigt opslag.
 *
 * @param mixed $slot
 * @return bool
 */
function fb_post_scheduler_editor_slot_is_placeholder($slot) {
    if (!is_array($slot)) {
        return true;
    }

    $text = isset($slot['text']) ? trim((string) $slot['text']) : '';
    $status = isset($slot['status']) ? (string) $slot['status'] : '';

    if ($status === 'posted' || $text !== '') {
        return false;
    }

    return empty($slot['enabled']);
}

/**
 * @param array<int, mixed> $fb_posts
 * @return bool
 */
function fb_post_scheduler_editor_posts_are_placeholders($fb_posts) {
    foreach ($fb_posts as $slot) {
        if (!fb_post_scheduler_editor_slot_is_placeholder($slot)) {
            return false;
        }
    }

    return true;
}

/**
 * Byg et meta-slot ud fra en række i fb_scheduled_posts.
 *
 * @param object $row
 * @return array<string, mixed>
 */
function fb_post_scheduler_editor_post_from_row($row) {
    $status = isset($row->status) && $row->status !== '' ? (string) $row->status : 'scheduled';
    if ($status === 'posting') {
        $status = 'scheduled';
    }

    $date = isset($row->scheduled_time) ? (string) $row->scheduled_time : '';
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $date)) {
        $date .= ':00';
    }

    $slot = array(
        'text' => isset($row->message) ? (string) $row->message : '',
        'date' => $date,
        'enabled' => $status !== 'posted',
        'status' => $status,
        'target_type' => 'page',
    );

    if (!empty($row->image_id)) {
        $slot['image_id'] = (int) $row->image_id;
    }

    if ($status === 'posted' && !empty($row->fb_post_id)) {
        $slot['fb_post_id'] = (string) $row->fb_post_id;
    }

    return $slot;
}

/**
 * Opslag til meta-boksen. Database-rækker vises når _fb_posts er tom.
 *
 * @param int $post_id
 * @return array<int, array<string, mixed>>
 */
function fb_post_scheduler_get_editor_posts($post_id) {
    $post_id = absint($post_id);
    $fb_posts = get_post_meta($post_id, '_fb_posts', true);
    if (!is_array($fb_posts)) {
        $fb_posts = array();
    }

    $rows = fb_post_scheduler_get_scheduled_rows_for_post($post_id);
    $only_placeholders = ($fb_posts === array()) || fb_post_scheduler_editor_posts_are_placeholders($fb_posts);

    if ($rows !== array() && $only_placeholders) {
        $fb_posts = array();
        foreach ($rows as $row) {
            $fb_posts[(int) $row->post_index] = fb_post_scheduler_editor_post_from_row($row);
        }
        ksort($fb_posts);
    } elseif ($rows !== array()) {
        foreach ($rows as $row) {
            $index = (int) $row->post_index;
            if (!isset($fb_posts[$index]) || fb_post_scheduler_editor_slot_is_placeholder($fb_posts[$index])) {
                $fb_posts[$index] = fb_post_scheduler_editor_post_from_row($row);
            }
        }
        ksort($fb_posts);
    }

    if ($fb_posts === array()) {
        $fb_posts = array(
            array(
                'text' => '',
                'date' => date('Y-m-d H:i:s', strtotime('+1 day') ?: time()),
                'enabled' => false,
                'status' => 'scheduled',
            ),
        );
    }

    return $fb_posts;
}

/**
 * Slet planlagte rækker, men behold opslag der allerede er postet.
 *
 * @param int $post_id
 * @return int|false
 */
function fb_post_scheduler_delete_unposted_scheduled_posts($post_id) {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();

    return $wpdb->query($wpdb->prepare(
        "DELETE FROM {$table_name} WHERE post_id = %d AND status != %s",
        absint($post_id),
        'posted'
    ));
}

/**
 * Ledigt opslagsindeks på et indlæg. Beholder det nuværende indeks, når det er ledigt.
 *
 * @param int $post_id   Indlægget opslaget flyttes til.
 * @param int $preferred Indeks på det oprindelige indlæg.
 */
function fb_post_scheduler_next_reassign_index(int $post_id, int $preferred): int {
    $meta = get_post_meta($post_id, '_fb_posts', true);
    $meta_blocks = is_array($meta)
        && isset($meta[$preferred])
        && !fb_post_scheduler_editor_slot_is_placeholder($meta[$preferred]);

    if (!fb_post_scheduler_post_index_is_taken($post_id, $preferred) && !$meta_blocks) {
        return $preferred;
    }

    return fb_post_scheduler_allocate_post_index($post_id);
}

/**
 * Meta uden rigtige opslag kan erstattes, så en tom standardrække ikke bliver hængende.
 *
 * @param mixed $fb_posts
 * @return array<int, mixed>
 */
function fb_post_scheduler_real_post_slots($fb_posts): array {
    if (!is_array($fb_posts) || fb_post_scheduler_editor_posts_are_placeholders($fb_posts)) {
        return array();
    }

    foreach ($fb_posts as $key => $slot) {
        if (fb_post_scheduler_editor_slot_is_placeholder($slot)) {
            unset($fb_posts[$key]);
        }
    }

    return $fb_posts;
}

/**
 * Om indlægget stadig har et opslag, cron skal køre.
 *
 * @param int $post_id WordPress-indlægget.
 */
function fb_post_scheduler_post_has_active_schedule(int $post_id): bool {
    global $wpdb;
    $table_name = fb_post_scheduler_get_table_name();
    $active_rows = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table_name} WHERE post_id = %d AND status IN (%s, %s, %s)",
        $post_id,
        'scheduled',
        'posting',
        'error'
    ));

    if ($active_rows > 0) {
        return true;
    }

    $fb_posts = get_post_meta($post_id, '_fb_posts', true);
    if (!is_array($fb_posts)) {
        return false;
    }

    foreach ($fb_posts as $slot) {
        if (!is_array($slot) || empty($slot['enabled'])) {
            continue;
        }
        if (!isset($slot['status']) || $slot['status'] !== 'posted') {
            return true;
        }
    }

    return false;
}

/**
 * Sørg for at cron og meta-boksen også gælder den post type, opslaget flyttes til.
 *
 * @param string $post_type Post type-navn.
 * @return bool Om typen blev tilføjet nu.
 */
function fb_post_scheduler_ensure_post_type_enabled(string $post_type): bool {
    if ($post_type === '' || in_array($post_type, array('attachment', 'revision'), true)) {
        return false;
    }

    $selected = get_option('fb_post_scheduler_post_types', array());
    if (!is_array($selected)) {
        $selected = array();
    }

    if (in_array($post_type, $selected, true)) {
        return false;
    }

    $selected[] = $post_type;
    update_option('fb_post_scheduler_post_types', array_values($selected));

    return true;
}

/**
 * Flyt ét planlagt opslag til et andet WordPress-indlæg.
 *
 * @param int $scheduled_id    Række-id i fb_scheduled_posts.
 * @param int $target_post_id  Indlægget opslaget skal knyttes til.
 * @return array<string, mixed>|WP_Error
 */
function fb_post_scheduler_reassign_scheduled_post(int $scheduled_id, int $target_post_id) {
    global $wpdb;

    $scheduled_id = absint($scheduled_id);
    $target_post_id = absint($target_post_id);
    $target = get_post($target_post_id);

    if (!$scheduled_id || !$target instanceof WP_Post) {
        return new WP_Error(
            'fb_reassign_missing',
            __('Vælg et indlæg, opslaget skal flyttes til.', 'fb-post-scheduler')
        );
    }

    if (!current_user_can('edit_post', $target_post_id)) {
        return new WP_Error(
            'fb_reassign_cap',
            __('Du kan ikke redigere det valgte indlæg.', 'fb-post-scheduler')
        );
    }

    if (in_array($target->post_type, array('attachment', 'revision'), true) || $target->post_status === 'trash') {
        return new WP_Error(
            'fb_reassign_target',
            __('Opslaget kan ikke knyttes til det valgte indlæg.', 'fb-post-scheduler')
        );
    }

    $table_name = fb_post_scheduler_get_table_name();
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$table_name} WHERE id = %d",
        $scheduled_id
    ));

    if (!$row) {
        return new WP_Error(
            'fb_reassign_missing',
            __('Det planlagte opslag blev ikke fundet.', 'fb-post-scheduler')
        );
    }

    if (!in_array($row->status, array('scheduled', 'error'), true)) {
        return new WP_Error(
            'fb_reassign_status',
            __('Opslaget er allerede sendt og kan ikke flyttes.', 'fb-post-scheduler')
        );
    }

    $from_post_id = (int) $row->post_id;
    $from_index = (int) $row->post_index;

    if ($from_post_id === $target_post_id) {
        return new WP_Error(
            'fb_reassign_same',
            __('Opslaget er allerede knyttet til det indlæg.', 'fb-post-scheduler')
        );
    }

    if ($from_post_id && get_post($from_post_id) && !current_user_can('edit_post', $from_post_id)) {
        return new WP_Error(
            'fb_reassign_cap',
            __('Du kan ikke redigere indlægget, opslaget ligger på nu.', 'fb-post-scheduler')
        );
    }

    $source_posts = get_post_meta($from_post_id, '_fb_posts', true);
    if (is_array($source_posts) && isset($source_posts[$from_index]) && is_array($source_posts[$from_index])) {
        $slot = $source_posts[$from_index];
    } else {
        $slot = fb_post_scheduler_editor_post_from_row($row);
    }

    $new_index = fb_post_scheduler_next_reassign_index($target_post_id, $from_index);
    $target_posts = fb_post_scheduler_real_post_slots(get_post_meta($target_post_id, '_fb_posts', true));
    $target_posts[$new_index] = $slot;
    ksort($target_posts);

    $target_before = get_post_meta($target_post_id, '_fb_posts', true);
    update_post_meta($target_post_id, '_fb_posts', $target_posts);

    $updated = $wpdb->update(
        $table_name,
        array(
            'post_id' => $target_post_id,
            'post_index' => $new_index,
            'post_title' => get_the_title($target_post_id),
        ),
        array('id' => $scheduled_id),
        array('%d', '%d', '%s'),
        array('%d')
    );

    if ($updated === false) {
        if (is_array($target_before) && $target_before !== array()) {
            update_post_meta($target_post_id, '_fb_posts', $target_before);
        } else {
            delete_post_meta($target_post_id, '_fb_posts');
        }

        return new WP_Error(
            'fb_reassign_db',
            __('Opslaget kunne ikke flyttes. Prøv igen.', 'fb-post-scheduler')
        );
    }

    if (is_array($source_posts) && isset($source_posts[$from_index])) {
        unset($source_posts[$from_index]);
        $source_posts = fb_post_scheduler_real_post_slots($source_posts);
        if ($source_posts === array()) {
            delete_post_meta($from_post_id, '_fb_posts');
        } else {
            update_post_meta($from_post_id, '_fb_posts', $source_posts);
        }
    }

    $source_times = get_post_meta($from_post_id, '_fb_scheduled_times', true);
    $moved_time = is_array($source_times) && array_key_exists($from_index, $source_times)
        ? $source_times[$from_index]
        : (isset($slot['date']) ? $slot['date'] : $row->scheduled_time);

    if (is_array($source_times) && array_key_exists($from_index, $source_times)) {
        unset($source_times[$from_index]);
        if ($source_times === array()) {
            delete_post_meta($from_post_id, '_fb_scheduled_times');
        } else {
            update_post_meta($from_post_id, '_fb_scheduled_times', $source_times);
        }
    }

    if ($moved_time) {
        $target_times = get_post_meta($target_post_id, '_fb_scheduled_times', true);
        if (!is_array($target_times)) {
            $target_times = array();
        }
        $target_times[$new_index] = $moved_time;
        update_post_meta($target_post_id, '_fb_scheduled_times', $target_times);
    }

    if (!empty($slot['enabled']) && (!isset($slot['status']) || $slot['status'] !== 'posted')) {
        update_post_meta($target_post_id, '_fb_post_enabled', '1');
    }

    if ($from_post_id && !fb_post_scheduler_post_has_active_schedule($from_post_id)) {
        delete_post_meta($from_post_id, '_fb_post_enabled');
    }

    $post_type_added = fb_post_scheduler_ensure_post_type_enabled($target->post_type);
    fb_post_scheduler_log(
        'Flyttede planlagt opslag #' . $scheduled_id . ' fra post ' . $from_post_id . ' til post ' . $target_post_id,
        $target_post_id
    );

    $type_object = get_post_type_object($target->post_type);
    $type_label = ($type_object && !empty($type_object->labels->singular_name))
        ? $type_object->labels->singular_name
        : $target->post_type;

    return array(
        'scheduled_id' => $scheduled_id,
        'post_id' => $target_post_id,
        'post_index' => $new_index,
        'title' => get_the_title($target_post_id),
        'edit_url' => get_edit_post_link($target_post_id, 'raw') ?: admin_url('post.php?post=' . $target_post_id . '&action=edit'),
        'type_label' => fb_post_scheduler_get_linked_post_type_label($target_post_id),
        'post_type_added' => $post_type_added,
        'added_type_label' => $type_label,
    );
}
