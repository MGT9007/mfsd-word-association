<?php
/**
 * Plugin Name: MFSD Word Association
 * Description: Rapid word association game with AI-powered insights
 * Version: 4.1.0
 * Author: MisterT9007
 * Requires Plugins: mfsd-content
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/includes/mfsd-shared-helpers.php';    // 4.0.0: copied unchanged from the Week 2 plugins
require_once __DIR__ . '/includes/class-mfsd-parent-tabs.php'; // 4.0.0: two-tab parent view (#16)
require_once __DIR__ . '/includes/class-wa-content.php';       // 4.0.0: safeguarding, parent summary, Context section (pure)

final class MFSD_Word_Association {
    const VERSION = '4.1.0';
    const NONCE_ACTION = 'mfsd_word_assoc_nonce';
    const TASK_SLUG    = 'word_association';

    const MAP_SUMMARY     = 'mfsd_stevegpt_map_word_association_summary'; // slot registered by SteveGPT core
    const MAP_CHAT        = 'mfsd_stevegpt_map_wa_student_chat';
    const MAP_PARENT      = 'mfsd_stevegpt_map_wa_parent_summary';
    const MAP_PARENT_CHAT = 'mfsd_stevegpt_map_wa_parent_chat';

    const UNAVAILABLE_MSG = "Steve's having a quick break. Your answers are saved, so try again in a few minutes.";
    
    const TBL_CARDS = 'mfsd_flashcards_cards';
    const TBL_ASSOCIATIONS = 'mfsd_word_associations';
    
    public static function instance() {
        static $i = null;
        return $i ?: $i = new self();
    }
    
    private function __construct() {
        register_activation_hook(__FILE__, array($this, 'install'));
        add_action('init', array($this, 'assets'));
        add_shortcode('mfsd_word_association', array($this, 'shortcode'));
        add_action('rest_api_init', array($this, 'register_routes'));
        add_action('admin_menu', array($this, 'admin_menu'));

        // 4.0.0 (#16): safeguarding, parent summary cache, Content service, one-off upgrade
        add_action( 'mfsd_concern_flag_raised', array( $this, 'on_flag_raised' ), 10, 3 );
        add_filter( 'mfsd_safeguarding_sources', function ( $s ) { $s[ self::TASK_SLUG ] = 'Word Association'; return $s; } );
        add_action( 'plugins_loaded', function () {
            if ( function_exists( 'mfsd_content_register' ) ) {
                mfsd_content_register( 'word_association', array( 'task' => self::TASK_SLUG, 'audience' => 'both', 'get' => array( $this, 'content_section' ) ) );
            }
        } );
        add_action( 'plugins_loaded', array( $this, 'check_version' ), 20 ); // after the parent_ai_summary column migration
    }

    /**
     * 4.0.0: the per-word parent summaries are replaced by one whole-task summary (Mark, 7 Dec 2026),
     * so the old ones are cleared once.
     */
    public function check_version() {
        if ( get_option( 'mfsd_wa_version' ) === self::VERSION ) return;
        global $wpdb;
        $table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
            $wpdb->query( "UPDATE `{$table}` SET parent_ai_summary = NULL" );
        }
        update_option( 'mfsd_wa_version', self::VERSION );
    }

    /** A new flag on this task means Steve's cached parent summary must be rewritten. */
    public function on_flag_raised( $flag_id, $user_id, $source_task ) {
        if ( $source_task !== self::TASK_SLUG ) return;
        global $wpdb;
        MFSD_Parent_Tabs::clear_parent_summary( $wpdb->prefix . self::TBL_ASSOCIATIONS, (int) $user_id );
    }

    /* ── Safeguarding helpers (mfsd-safeguarding) ─────────────────────────── */

    private function all_flags( int $student_id ): array {
        return function_exists( 'mfsd_get_concern_flags' ) ? (array) mfsd_get_concern_flags( $student_id, self::TASK_SLUG, false, true ) : array();
    }

    /** Flags a parent may see: not closed, unreleased moderation left out. */
    private function parent_flags( int $student_id ): array {
        return function_exists( 'mfsd_get_open_concern_flags' ) ? (array) mfsd_get_open_concern_flags( $student_id, self::TASK_SLUG ) : array();
    }

    private function sg_ctx( string $kind, int $child_id, array $extra = array() ): array {
        return array_merge( array( 'kind' => $kind, 'source_task' => self::TASK_SLUG, 'user_id' => $child_id ), $extra );
    }

    /** The child's rows, newest first (arrays). */
    private function rows( int $student_id, int $limit = 50 ): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM $table WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT %d", $student_id, $limit
        ), ARRAY_A );
    }

    /** 4.0.0 (24i): this task's results for mfsd-content; flagged answers are never carried. */
    public function content_section( int $student_id ): ?array {
        return MFSD_WA_Content::section( $this->rows( $student_id, 20 ), MFSD_WA_Content::flagged_refs( $this->all_flags( $student_id ) ) );
    }
    
    public function install() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        
        $cards = $wpdb->prefix . self::TBL_CARDS;
        $assoc = $wpdb->prefix . self::TBL_ASSOCIATIONS;
        
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        
        // Word cards table (reusing your flashcards structure)
        dbDelta("CREATE TABLE $cards (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            word VARCHAR(100) NOT NULL,
            category VARCHAR(100) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_active (active),
            KEY idx_category (category)
        ) $charset;");
        
        // Associations table
        dbDelta("CREATE TABLE $assoc (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            card_id BIGINT UNSIGNED NOT NULL,
            word VARCHAR(100) NOT NULL,
            association_1 TEXT NOT NULL,
            association_2 TEXT NOT NULL,
            association_3 TEXT NOT NULL,
            time_taken INT NOT NULL DEFAULT 0,
            ai_summary TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user (user_id),
            KEY idx_card (card_id),
            KEY idx_created (created_at)
        ) $charset;");
        
        // Insert sample words if table is empty
        $count = $wpdb->get_var("SELECT COUNT(*) FROM $cards");
        if ($count == 0) {
            $this->insert_sample_words();
        }
    }
    
    private function insert_sample_words() {
        global $wpdb;
        $table = $wpdb->prefix . self::TBL_CARDS;
        
        $words = array(
            // Growth & Development
            array('Success', 'Growth & Development'),
            array('Failure', 'Growth & Development'),
            array('Challenge', 'Growth & Development'),
            array('Growth', 'Growth & Development'),
            array('Learning', 'Growth & Development'),
            array('Practice', 'Growth & Development'),
            
            // Emotions & Feelings
            array('Fear', 'Emotions & Feelings'),
            array('Joy', 'Emotions & Feelings'),
            array('Anxiety', 'Emotions & Feelings'),
            array('Confidence', 'Emotions & Feelings'),
            array('Hope', 'Emotions & Feelings'),
            array('Pride', 'Emotions & Feelings'),
            
            // Relationships
            array('Friendship', 'Relationships'),
            array('Trust', 'Relationships'),
            array('Communication', 'Relationships'),
            array('Teamwork', 'Relationships'),
            array('Support', 'Relationships'),
            array('Conflict', 'Relationships'),
            
            // Future & Goals
            array('Dream', 'Future & Goals'),
            array('Goal', 'Future & Goals'),
            array('Career', 'Future & Goals'),
            array('Ambition', 'Future & Goals'),
            array('Plan', 'Future & Goals'),
            array('Vision', 'Future & Goals'),
            
            // Self & Identity
            array('Identity', 'Self & Identity'),
            array('Strength', 'Self & Identity'),
            array('Weakness', 'Self & Identity'),
            array('Talent', 'Self & Identity'),
            array('Passion', 'Self & Identity'),
            array('Value', 'Self & Identity'),
        );
        
        foreach ($words as $word) {
            $wpdb->insert($table, array(
                'word' => $word[0],
                'category' => $word[1],
                'active' => 1
            ));
        }
    }
    
    public function assets() {
        $ver = self::VERSION;
        $url = plugin_dir_url(__FILE__);
        $path = plugin_dir_path(__FILE__);
        
        // Debug: Check if files exist
        $css_path = $path . 'assets/mfsd-word-association.css';
        $js_path = $path . 'assets/mfsd-word-association.js';
        
        if (current_user_can('manage_options') && isset($_GET['debug_wa'])) {
            echo '<div style="background: #fff; border: 2px solid red; padding: 20px; margin: 20px;">';
            echo '<h3>Word Association Debug Info</h3>';
            echo '<p><strong>Plugin URL:</strong> ' . $url . '</p>';
            echo '<p><strong>Plugin Path:</strong> ' . $path . '</p>';
            echo '<p><strong>CSS exists:</strong> ' . (file_exists($css_path) ? 'YES ✓' : 'NO ✗') . '</p>';
            echo '<p><strong>CSS path:</strong> ' . $css_path . '</p>';
            echo '<p><strong>JS exists:</strong> ' . (file_exists($js_path) ? 'YES ✓' : 'NO ✗') . '</p>';
            echo '<p><strong>JS path:</strong> ' . $js_path . '</p>';
            echo '<p><strong>Assets folder exists:</strong> ' . (is_dir($path . 'assets') ? 'YES ✓' : 'NO ✗') . '</p>';
            if (is_dir($path . 'assets')) {
                echo '<p><strong>Assets folder contents:</strong></p><pre>';
                print_r(scandir($path . 'assets'));
                echo '</pre>';
            }
            echo '</div>';
        }
        
        wp_register_style('mfsd-word-assoc-css', $url . 'assets/mfsd-word-association.css', array(), $ver);
        // Parent CSS — loaded after student CSS (dependency) so its overrides win the cascade.
        wp_register_style('mfsd-word-assoc-parent-css', $url . 'assets/mfsd-word-association-parent.css', array('mfsd-word-assoc-css'), $ver);
        wp_register_script('mfsd-word-assoc-js', $url . 'assets/mfsd-word-association.js', array(), $ver, true);
    }
    
    public function shortcode($atts) {
        $atts = shortcode_atts(array(
            'category' => '',
            'timer' => 20
        ), $atts);

        if (!is_user_logged_in()) {
            return '<p class="wa-error">Please log in to play word association.</p>';
        }
        // 4.0.0 (#16): safeguarding is required. Without it the child's words can't be checked, so the task is closed.
        if ( ! function_exists( 'mfsd_safeguarding_check' ) ) {
            return '<p style="text-align:center;padding:40px;color:#555;">' . esc_html( self::UNAVAILABLE_MSG ) . '</p>';
        }
        // 4.0.0 (#16): parents get the two-tab view; they skip the ordering gate.
        if ( MFSD_Parent_Tabs::is_parent_view() ) {
            return $this->parent_view();
        }

        $user_id = get_current_user_id();

        // ── Ordering gate ──────────────────────────────────────────────────
        if ( function_exists( 'mfsd_get_task_status' ) && get_option( 'mfsd_wa_course_management', 1 ) ) {
            $status = mfsd_get_task_status( $user_id, self::TASK_SLUG );

            if ( $status === 'locked' ) {
                if ( function_exists( 'mfsd_ordering_locked_message' ) ) {
                    return mfsd_ordering_locked_message( self::TASK_SLUG );
                }
                return '<p style="text-align:center;padding:40px;color:#555;">This activity is not available yet. Please complete the previous activity first.</p>';
            }

            if ( $status === 'available' ) {
                mfsd_set_task_status( $user_id, self::TASK_SLUG, 'in_progress' );
            }
        }
        // ── End ordering gate ──────────────────────────────────────────────

        // Student chat: 4.0.0 gives it the child's own words as context.
        $chatbot_id   = get_option( self::MAP_CHAT, '' );
        $chatbot_html = '';
        if ( $chatbot_id && shortcode_exists( 'stevegpt_chatbot' ) ) {
            $context      = MFSD_WA_Content::child_chat_context( $this->first_name( $user_id ), $this->rows( $user_id, 10 ), $this->all_flags( $user_id ) );
            $chatbot_html = do_shortcode( '[stevegpt_chatbot id="' . esc_attr( $chatbot_id ) . '"'
                . ( $context !== '' ? ' context="' . esc_attr( $context ) . '"' : '' ) . ']' );
        }

        wp_enqueue_style('mfsd-word-assoc-css');
        wp_enqueue_script('mfsd-word-assoc-js');

        wp_localize_script('mfsd-word-assoc-js', 'MFSD_WA_CFG', array(
            'userId'      => $user_id,
            'role'        => '',
            'studentId'   => 0,
            'restUrl'     => rest_url('mfsd-word-assoc/v1/'),
            'nonce'       => wp_create_nonce('wp_rest'),
            'category'    => $atts['category'],
            'timer'       => intval($atts['timer']),
            'mode'        => get_option('mfsd_wa_mode', 1),
            'wordCount'   => get_option('mfsd_wa_word_count', 1),
            'maxLength'   => MFSD_WA_Content::MAX_LEN,
            'badgesUrl'   => home_url( '/badges/' ) /* #27: the academy's own address, not mfsd.me */,
            'portalUrl'   => home_url( '/about/parent-portal-home/?course_id=1&student_id=' ) . $user_id,
            'hasChatbot'  => ! empty( $chatbot_html ),
        ));

        $output = '';
        if ( $chatbot_html ) {
            $output .= '<div id="mfsd-wa-chatbot-container" style="display:none;">' . $chatbot_html . '</div>';
        }
        $output .= '<div id="mfsd-word-assoc-root"></div>';
        return $output;
    }

    /**
     * 4.0.0 (#16): "{Child}'s view" (their words, read-only, withheld answers hidden) and Steve's
     * "Parent view" (one summary over every word, then the parent chat).
     */
    private function parent_view(): string {
        $viewer_id  = get_current_user_id();
        $student_id = MFSD_Parent_Tabs::requested_student_id();
        if ( ! $student_id || $student_id === $viewer_id ) {
            return '<p style="text-align:center;padding:40px;color:#555;">Open this task from your child\'s Course Progress page to see their results.</p>';
        }
        if ( is_wp_error( MFSD_Parent_Tabs::assert_linked( $viewer_id, $student_id ) ) ) {
            return '<p style="text-align:center;padding:40px;color:#555;">You don\'t have access to this student\'s results.</p>';
        }

        $child_name = MFSD_Parent_Tabs::child_first_name( $student_id );
        wp_enqueue_style( 'mfsd-word-assoc-css' );
        wp_enqueue_style( 'mfsd-word-assoc-parent-css' );
        wp_enqueue_script( 'mfsd-word-assoc-js' );
        wp_localize_script( 'mfsd-word-assoc-js', 'MFSD_WA_CFG', array(
            'userId'     => $viewer_id,
            'role'       => 'parent',
            'studentId'  => $student_id,
            'childName'  => $child_name,
            'restUrl'    => rest_url( 'mfsd-word-assoc/v1/' ),
            'nonce'      => wp_create_nonce( 'wp_rest' ),
            'hasChatbot' => false,
        ) );

        $parent_html = $this->parent_panel_html( $student_id, $viewer_id, false );
        $chat_id     = get_option( self::MAP_PARENT_CHAT, '' );
        $rows        = $this->rows( $student_id, 10 );
        if ( $rows && $chat_id && shortcode_exists( 'stevegpt_chatbot' ) ) {
            $withheld     = MFSD_WA_Content::withheld_refs( $this->all_flags( $student_id ) );
            $context      = MFSD_WA_Content::chat_context( $child_name, $rows, $withheld, true );
            $parent_html .= '<div class="mfsd-wa-parent-chat">' . do_shortcode( '[stevegpt_chatbot id="' . esc_attr( $chat_id ) . '"'
                . ( $context !== '' ? ' context="' . esc_attr( $context ) . '"' : '' ) . ']' ) . '</div>';
        }

        return MFSD_Parent_Tabs::render_tabs(
            '<div id="mfsd-word-assoc-root"></div>',
            $parent_html,
            ! empty( $this->parent_flags( $student_id ) ),
            $child_name
        );
    }

    /** First name from the Content service (24i). */
    private function first_name( int $user_id ): string {
        $n = function_exists( 'mfsd_content_first_name' ) ? trim( mfsd_content_first_name( $user_id ) ) : '';
        return $n !== '' ? $n : MFSD_Parent_Tabs::child_first_name( $user_id );
    }

    /**
     * Parent tab HTML. With $allow_generate false (page render) only a cached summary is used; otherwise a
     * placeholder lets the JS fetch /parent-summary, which may call SteveGPT.
     */
    private function parent_panel_html( int $student_id, int $viewer_id, bool $allow_generate ): string {
        global $wpdb;
        $table    = $wpdb->prefix . self::TBL_ASSOCIATIONS;
        $child    = MFSD_Parent_Tabs::child_first_name( $student_id );
        $flags    = $this->parent_flags( $student_id );
        $fallback = MFSD_Parent_Tabs::concern_fallback_html( $flags, $child );
        $lead     = $flags ? MFSD_Parent_Tabs::CONCERN_TITLE : '';
        $rows     = $this->rows( $student_id );

        if ( ! $rows ) {
            return '<div class="mfsd-pt__parent">' . $fallback . '<p>' . esc_html( $child )
                 . ' hasn\'t done Word Association yet. Steve\'s parent summary will appear here once they have.</p></div>';
        }

        $cached = trim( (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT parent_ai_summary FROM $table WHERE user_id = %d AND parent_ai_summary IS NOT NULL AND parent_ai_summary <> '' LIMIT 1", $student_id
        ) ) );
        if ( $cached === '' && ! $allow_generate ) {
            return '<div class="mfsd-pt__loading" id="mfsd-wa-parent-root">Steve is preparing your parent summary…</div>';
        }

        $text = $cached !== '' ? $cached : MFSD_Parent_Tabs::get_or_generate_parent_summary( $table, $student_id, function () use ( $rows, $student_id, $viewer_id, $flags, $child ) {
            $bot = mfsd_steve_chatbot( self::MAP_PARENT );
            if ( ! $bot ) return '';
            $age    = function_exists( 'mfsd_content_age' ) ? mfsd_content_age( $student_id ) : null;
            $prompt = MFSD_WA_Content::parent_prompt( $child, $age, $rows, MFSD_WA_Content::withheld_refs( $this->all_flags( $student_id ) ), ! empty( $flags ) );
            $raw    = mfsd_steve_query( $bot, $prompt, $viewer_id, 'parent summary', $this->sg_ctx( 'parent_summary', $student_id, array( 'flags' => $flags ) ) );
            if ( $raw === '' ) return '';
            $note = MFSD_Parent_Tabs::extract_parent_note( $raw );
            if ( $note !== '' && function_exists( 'mfsd_concern_save_parent_note' ) ) mfsd_concern_save_parent_note( $student_id, self::TASK_SLUG, $note );
            // Keep [SECTION:] headings; drop any other stray markers.
            return trim( preg_replace( '/\[\s*(?!SECTION\b)[A-Z_]{2,}\s*:[^\]]*\]/i', '', $raw ) );
        } );

        if ( $text === '' ) {
            return '<div class="mfsd-pt__parent">' . $fallback
                 . '<p>Steve\'s parent summary isn\'t available right now. Please try again in a few minutes.</p></div>';
        }
        return MFSD_Parent_Tabs::build_parent_html( $text, $lead, $fallback );
    }

    public function register_routes() {
        $ns = 'mfsd-word-assoc/v1';
        
        // Get random word
        register_rest_route($ns, '/word', array(
            'methods' => 'GET',
            'callback' => array($this, 'api_get_word'),
            'permission_callback' => array($this, 'check_permission')
        ));
        
        // Save associations and get AI summary
        register_rest_route($ns, '/save', array(
            'methods' => 'POST',
            'callback' => array($this, 'api_save_associations'),
            'permission_callback' => array($this, 'check_permission')
        ));
        
        // Get user history
        register_rest_route($ns, '/history', array(
            'methods' => 'GET',
            'callback' => array($this, 'api_get_history'),
            'permission_callback' => array($this, 'check_permission')
        ));

        // Get a student's history — for linked parents viewing via the parent portal
        register_rest_route($ns, '/student-history', array(
            'methods' => 'GET',
            'callback' => array($this, 'api_get_student_history'),
            'permission_callback' => array($this, 'check_permission')
        ));

        // Generate/retrieve parent-facing AI summary for an association result
        register_rest_route($ns, '/parent-summary', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'api_get_parent_summary'),
            'permission_callback' => array($this, 'check_permission')
        ));
    }
    
    public function check_permission() {
        return is_user_logged_in();
    }
    
    public function api_get_word($req) {
        global $wpdb;
        $table = $wpdb->prefix . self::TBL_CARDS;
        $user_id = get_current_user_id();
        
        // Get mode settings
        $mode = get_option('mfsd_wa_mode', 1);
        $selected_words = get_option('mfsd_wa_selected_words', array());
        
        if ($mode == 2 && !empty($selected_words)) {
            // Mode 2: Return next word from selected list that user hasn't completed
            $assoc_table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
            
            // Get words user has already completed
            $completed_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT card_id FROM $assoc_table WHERE user_id = %d",
                $user_id
            ));
            
            // Find first word in selected list that hasn't been completed
            $remaining = array_diff($selected_words, $completed_ids);
            
            if (empty($remaining)) {
                return new WP_Error('all_complete', 'All words completed', array('status' => 404));
            }
            
            // Get the next word from remaining
            $next_id = reset($remaining);
            $word = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM $table WHERE id = %d",
                $next_id
            ));
            
        } else {
            // Mode 1: Random selection from active words
            $category = sanitize_text_field($req->get_param('category'));
            
            $where = "active = 1";
            if (!empty($category)) {
                $where .= $wpdb->prepare(" AND category = %s", $category);
            }
            
            $word = $wpdb->get_row(
                "SELECT * FROM $table WHERE $where ORDER BY RAND() LIMIT 1"
            );
            
            $completed_ids = array(); // Not used in Mode 1
        }
        
        if (!$word) {
            return new WP_Error('no_words', 'No words available', array('status' => 404));
        }
        
        // Include mode info in response
        return rest_ensure_response(array(
            'success' => true,
            'word' => $word,
            'mode' => $mode,
            'total_words' => $mode == 2 ? count($selected_words) : null,
            'completed' => $mode == 2 ? count($completed_ids) : null
        ));
    }
    
    public function api_save_associations($req) {
        global $wpdb;
        $table = $wpdb->prefix . self::TBL_ASSOCIATIONS;

        // 4.0.0 (#16): the child's words can't be accepted without the safeguarding check (Safeguarding spec §3.1).
        if ( ! function_exists( 'mfsd_safeguarding_check' ) ) {
            return new WP_Error( 'safeguarding_unavailable', self::UNAVAILABLE_MSG, array( 'status' => 503 ) );
        }

        $user_id = get_current_user_id();
        $card_id = intval($req->get_param('card_id'));
        $word = sanitize_text_field($req->get_param('word'));
        $assoc1 = MFSD_WA_Content::trim_answer( sanitize_textarea_field( (string) $req->get_param('association_1') ) );
        $assoc2 = MFSD_WA_Content::trim_answer( sanitize_textarea_field( (string) $req->get_param('association_2') ) );
        $assoc3 = MFSD_WA_Content::trim_answer( sanitize_textarea_field( (string) $req->get_param('association_3') ) );
        $time_taken = intval($req->get_param('time_taken'));

        // Save first, so each answer's safeguarding ref can name its row ('wa:<row>:<n>').
        $wpdb->insert($table, array(
            'user_id' => $user_id,
            'card_id' => $card_id,
            'word' => $word,
            'association_1' => $assoc1,
            'association_2' => $assoc2,
            'association_3' => $assoc3,
            'time_taken' => $time_taken,
            'created_at' => current_time('mysql')
        ));
        $row_id = (int) $wpdb->insert_id;

        // Keyword check on every answer, before any AI call. mfsd_safeguarding_check() raises the flag itself.
        $severities = array();
        foreach ( array( 1 => $assoc1, 2 => $assoc2, 3 => $assoc3 ) as $n => $answer ) {
            if ( $answer === '' || $answer === '(no response)' ) continue;
            $hit = mfsd_safeguarding_check( $user_id, self::TASK_SLUG, $word, $answer, array(
                'field'      => 'association',
                'source_ref' => MFSD_WA_Content::ref( $row_id, $n ),
            ) );
            if ( $hit ) $severities[] = (string) ( $hit['severity'] ?? '' );
        }

        // Generate AI summary (Prompt Layer §7: ITEM)
        $ai_summary = $this->generate_ai_summary( $word, $assoc1, $assoc2, $assoc3, $user_id, $time_taken, MFSD_WA_Content::max_severity( $severities ) );
        if ( $row_id ) $wpdb->update( $table, array( 'ai_summary' => $ai_summary ), array( 'id' => $row_id ) );

        // A new word means Steve's whole-task parent summary must be rewritten.
        MFSD_Parent_Tabs::clear_parent_summary( $table, $user_id );

        // Get mode settings and progress
        $mode = get_option('mfsd_wa_mode', 1);
        $selected_words = get_option('mfsd_wa_selected_words', array());

        // Calculate completed count
        $completed_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT card_id FROM $table WHERE user_id = %d",
            $user_id
        ));

        // ── Notify ordering system ─────────────────────────────────────────
        if ( function_exists( 'mfsd_set_task_status' ) && get_option( 'mfsd_wa_course_management', 1 ) ) {
            $is_complete = false;
            if ( $mode == 2 ) {
                // Mode 2: complete only when ALL selected words have been done
                $is_complete = count( $completed_ids ) >= count( $selected_words );
            } else {
                // Mode 1: unlimited — first completed word unlocks the next task
                $is_complete = true;
            }
            if ( $is_complete ) {
                mfsd_set_task_status( $user_id, self::TASK_SLUG, 'completed' );
            } else {
                // Ensure in_progress is set if not already
                mfsd_set_task_status( $user_id, self::TASK_SLUG, 'in_progress' );
            }
        }
        // ── End ordering notification ──────────────────────────────────────

        return rest_ensure_response(array(
            'success'        => true,
            'summary'        => $ai_summary,
            'association_id' => $row_id,
            'association_1'  => $assoc1,
            'association_2'  => $assoc2,
            'association_3'  => $assoc3,
            'mode'           => $mode,
            'total_words'    => $mode == 2 ? count($selected_words) : null,
            'completed'      => $mode == 2 ? count($completed_ids) : null
        ));
    }

    private function generate_ai_summary($word, $assoc1, $assoc2, $assoc3, $user_id, $time_taken = 0, $severity = '') {
        $fallback = "I'm having trouble generating insights right now. Your associations have been saved!";
        $chatbot_id = get_option( self::MAP_SUMMARY, '' ) ?: get_option( 'mfsd_wa_chatbot_id', '' );
        if ( ! $chatbot_id || ! class_exists( 'SteveGPT_Chatbot' ) ) return $fallback;
        try {
            $chatbot = SteveGPT_Chatbot::get($chatbot_id);
            $prompt  = $chatbot->render_prompt([
                'word'          => $word,
                'association_1' => $assoc1,
                'association_2' => $assoc2,
                'association_3' => $assoc3,
                'time_taken'    => $time_taken . ' seconds',
            ]);
        } catch (Exception $e) {
            error_log('MFSD Word Association: AI summary error: ' . $e->getMessage());
            return $fallback;
        }
        $summary = mfsd_steve_query( $chatbot, $prompt, (int) $user_id, 'summary',
            $this->sg_ctx( 'item', (int) $user_id, $severity !== '' ? array( 'severity' => $severity ) : array() ) );
        return $summary !== '' ? $this->format_ai_summary($summary, $word, $assoc1, $assoc2, $assoc3) : $fallback;
    }

    private function format_ai_summary($summary, $word, $assoc1, $assoc2, $assoc3) {
        // Clean up AI response to ensure proper formatting.
        // 4.0.0: the child's words go into the patterns quoted ($q*), and into replacements as they are.
        $qw = preg_quote( (string) $word, '/' );
        $q1 = preg_quote( (string) $assoc1, '/' );
        $q2 = preg_quote( (string) $assoc2, '/' );
        $q3 = preg_quote( (string) $assoc3, '/' );

        // Remove any ### headers if present
        $summary = preg_replace('/^###\s+.*$/m', '', $summary);

        // Ensure bold markers use ** not just *
        $summary = preg_replace('/\*([^*]+)\*/', '**$1**', $summary);

        // Try to identify sections and add line breaks
        $patterns = [
            "/(\*\*\"$qw and [^\"]+\"\*\*:)/i",
            "/(\*\*$qw and [^:]+:\*\*)/i",
            "/(When you associate)/i",
            "/(Linking \"$qw\")/i",
            "/(Bringing all)/i",
            "/(In conclusion)/i"
        ];

        foreach ($patterns as $pattern) {
            $summary = preg_replace($pattern, "\n\n$1", $summary);
        }

        // Ensure association headers are bold if they're not already
        $safe_word = str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), (string) $word );
        $summary = preg_replace(
            "/\"$qw and ($q1|$q2|$q3)\":/i",
            "**\"$safe_word and $1\":**",
            $summary
        );

        // Clean up excessive line breaks (more than 2 in a row)
        $summary = preg_replace("/\n{3,}/", "\n\n", $summary);

        return trim($summary);
    }

    public function api_get_history($req) {
        global $wpdb;
        $table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
        
        $user_id = get_current_user_id();
        $limit = intval($req->get_param('limit')) ?: 10;
        
        $history = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE user_id = %d ORDER BY created_at DESC LIMIT %d",
            $user_id,
            $limit
        ));
        
        // Get mode settings and progress
        $mode = get_option('mfsd_wa_mode', 1);
        $selected_words = get_option('mfsd_wa_selected_words', array());
        
        // Get total completed count (distinct words)
        $completed_count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT card_id) FROM $table WHERE user_id = %d",
            $user_id
        ));
        
        return rest_ensure_response(array(
            'success' => true,
            'history' => $history,
            'mode' => $mode,
            'total_words' => $mode == 2 ? count($selected_words) : null,
            'completed' => $mode == 2 ? intval($completed_count) : null
        ));
    }

    public function api_get_student_history($req) {
        global $wpdb;

        $viewer_id  = get_current_user_id();
        $student_id = absint($req->get_param('student_id'));

        if (!$student_id) {
            return new WP_Error('missing_param', 'Missing student_id', array('status' => 400));
        }

        // 4.0.0: shared linked-parent check
        $linked = MFSD_Parent_Tabs::assert_linked( $viewer_id, $student_id );
        if ( is_wp_error( $linked ) ) return $linked;

        $table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
        $limit = min(absint($req->get_param('limit') ?: 20), 50);

        // 4.0.0 (#16): withheld answers (and Steve's reply to that word) never reach a parent.
        $history = MFSD_WA_Content::mask_rows( $this->rows( $student_id, $limit ), MFSD_WA_Content::withheld_refs( $this->all_flags( $student_id ) ) );
        foreach ( $history as $i => $row ) unset( $history[ $i ]['parent_ai_summary'] );

        $mode           = get_option('mfsd_wa_mode', 1);
        $selected_words = get_option('mfsd_wa_selected_words', array());
        $completed_count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT card_id) FROM $table WHERE user_id = %d",
            $student_id
        ));

        return rest_ensure_response(array(
            'success'     => true,
            'history'     => $history,
            'mode'        => $mode,
            'total_words' => $mode == 2 ? count($selected_words) : null,
            'completed'   => $mode == 2 ? intval($completed_count) : null,
        ));
    }

    /**
     * 4.0.0 (#16): Steve's one parent summary for the whole task (Mark, 7 Dec 2026). The old
     * association_id parameter is ignored.
     */
    public function api_get_parent_summary( WP_REST_Request $request ) {
        $viewer_id  = get_current_user_id();
        $student_id = (int) $request->get_param('student_id');

        $linked = MFSD_Parent_Tabs::assert_linked( $viewer_id, $student_id );
        if ( is_wp_error( $linked ) ) return $linked;

        return rest_ensure_response( array(
            'success'       => true,
            'html'          => $this->parent_panel_html( $student_id, $viewer_id, true ),
            'has_open_flag' => ! empty( $this->parent_flags( $student_id ) ),
        ) );
    }

    public function admin_menu() {
        add_menu_page(
            'Word Association',
            'Word Association',
            'manage_options',
            'mfsd-word-assoc',
            array($this, 'admin_page'),
            'dashicons-editor-quote',
            30
        );
    }
    
    public function admin_page() {
        global $wpdb;
        $cards_table = $wpdb->prefix . self::TBL_CARDS;
        
        // Handle mode settings save
        if (isset($_POST['action']) && $_POST['action'] === 'save_mode_settings' &&
            check_admin_referer('mfsd_word_assoc_mode_settings')) {
            
            $mode = intval($_POST['mode']); // 1 or 2
            $word_count = intval($_POST['word_count']); // 1-5
            $selected_words = isset($_POST['selected_words']) ? array_map('intval', $_POST['selected_words']) : array();
            $course_management = isset($_POST['course_management']) ? 1 : 0;
            
            update_option('mfsd_wa_mode', $mode);
            update_option('mfsd_wa_word_count', $word_count);
            update_option('mfsd_wa_selected_words', $selected_words);
            update_option('mfsd_wa_course_management', $course_management);
            
            echo '<div class="notice notice-success"><p>Mode settings saved successfully!</p></div>';
        }
        
        // Handle add word
        if (isset($_POST['action']) && $_POST['action'] === 'add_word' && 
            check_admin_referer('mfsd_word_assoc_add_word')) {
            
            $wpdb->insert($cards_table, array(
                'word' => sanitize_text_field($_POST['word']),
                'category' => sanitize_text_field($_POST['category']),
                'active' => 1
            ));
            
            echo '<div class="notice notice-success"><p>Word added successfully!</p></div>';
        }
        
        // Handle toggle active/inactive
        if (isset($_GET['toggle']) && check_admin_referer('mfsd_word_assoc_toggle_' . $_GET['toggle'])) {
            $word_id = intval($_GET['toggle']);
            $current = $wpdb->get_var($wpdb->prepare(
                "SELECT active FROM $cards_table WHERE id = %d",
                $word_id
            ));
            $new_status = $current ? 0 : 1;
            $wpdb->update(
                $cards_table,
                array('active' => $new_status),
                array('id' => $word_id)
            );
            $status_text = $new_status ? 'activated' : 'deactivated';
            echo '<div class="notice notice-success"><p>Word ' . $status_text . ' successfully!</p></div>';
        }

        // Handle delete
        if (isset($_GET['delete']) && check_admin_referer('mfsd_word_assoc_delete_' . $_GET['delete'])) {
            $wpdb->delete($cards_table, array('id' => intval($_GET['delete'])));
            echo '<div class="notice notice-success"><p>Word deleted!</p></div>';
        }

        // Handle reset student answers
        if (isset($_POST['action']) && $_POST['action'] === 'reset_student' &&
            check_admin_referer('mfsd_word_assoc_reset_student')) {

            $reset_user_id = intval($_POST['reset_user_id']);
            if ($reset_user_id > 0) {
                $assoc_table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
                $wpdb->delete($assoc_table, array('user_id' => $reset_user_id));

                // Also clear their ordering progress for this task
                if (function_exists('mfsd_get_task_order_row')) {
                    $wpdb->delete(
                        $wpdb->prefix . 'mfsd_task_progress',
                        array('student_id' => $reset_user_id, 'task_slug' => 'word_association')
                    );
                }

                $reset_user = get_user_by('id', $reset_user_id);
                $name = $reset_user ? $reset_user->display_name : 'Student';
                echo '<div class="notice notice-success"><p>' . esc_html($name) . '\'s Word Association answers and progress have been reset.</p></div>';
            }
        }
        
        // Get all words
        $words = $wpdb->get_results("SELECT * FROM $cards_table ORDER BY category, word");
        $categories = $wpdb->get_col("SELECT DISTINCT category FROM $cards_table WHERE category IS NOT NULL ORDER BY category");
        
        ?>
        <div class="wrap">
            <h1>Manage Word Association Cards</h1>
            
            <?php
            // Get current settings
            $current_mode = get_option('mfsd_wa_mode', 1);
            $current_word_count = get_option('mfsd_wa_word_count', 1);
            $current_selected_words = get_option('mfsd_wa_selected_words', array());
            $current_cm = get_option('mfsd_wa_course_management', 1);
            ?>
            
            <p class="description" style="margin-bottom:16px;">
                AI chatbot assignment is managed in <a href="<?php echo esc_url(admin_url('admin.php?page=stevegpt-chatbots&tab=word-association')); ?>">SteveGPT → Chatbots → Word Association</a>.
            </p>

            <h2>Mode Settings</h2>
            <form method="post" action="" id="mode-settings-form">
                <?php wp_nonce_field('mfsd_word_assoc_mode_settings'); ?>
                <input type="hidden" name="action" value="save_mode_settings">
                
                <table class="form-table">
                    <tr>
                        <th scope="row">Course Management</th>
                        <td>
                            <label>
                                <input type="checkbox" name="course_management" value="1"
                                       <?php checked($current_cm, 1); ?>>
                                <strong>Enable course ordering &amp; completion tracking</strong>
                            </label>
                            <p class="description">
                                When <strong>on</strong>: task locking, in-progress and completion states are tracked via MFSD Course Manager.<br>
                                When <strong>off</strong>: ordering logic is bypassed entirely — useful for testing and configuration.
                                <?php if (!function_exists('mfsd_get_task_status')): ?>
                                    <br><span style="color:#d63638;">⚠️ MFSD Ordering Utility plugin is not active.</span>
                                <?php endif; ?>
                            </p>
                        </td>
                    </tr>
                        <th scope="row">Mode</th>
                        <td>
                            <label>
                                <input type="radio" name="mode" value="1" <?php checked($current_mode, 1); ?> 
                                       onchange="toggleModeSettings()">
                                <strong>Mode 1:</strong> Random Words (Unlimited)
                            </label>
                            <p class="description">Users can do unlimited word associations with randomly selected active words.</p>
                            
                            <br><br>
                            
                            <label>
                                <input type="radio" name="mode" value="2" <?php checked($current_mode, 2); ?>
                                       onchange="toggleModeSettings()">
                                <strong>Mode 2:</strong> Fixed Word Set (Limited)
                            </label>
                            <p class="description">Users complete a specific set of words (1-5) that you choose.</p>
                        </td>
                    </tr>
                    
                    <tr id="word-count-row" style="display: <?php echo $current_mode == 2 ? 'table-row' : 'none'; ?>;">
                        <th scope="row"><label for="word_count">Number of Words</label></th>
                        <td>
                            <select name="word_count" id="word_count" onchange="updateWordPicker()">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <option value="<?php echo $i; ?>" <?php selected($current_word_count, $i); ?>>
                                        <?php echo $i; ?> Word<?php echo $i > 1 ? 's' : ''; ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                            <p class="description">Select how many words users must complete in Mode 2.</p>
                        </td>
                    </tr>
                    
                    <tr id="word-picker-row" style="display: <?php echo $current_mode == 2 ? 'table-row' : 'none'; ?>;">
                        <th scope="row">Select Words</th>
                        <td>
                            <p class="description" style="margin-top: 0;">Choose exactly <span id="required-count"><?php echo $current_word_count; ?></span> word(s):</p>
                            <div style="max-height: 300px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; background: #f9f9f9;">
                                <?php foreach ($words as $word): ?>
                                    <?php if ($word->active): ?>
                                        <label style="display: block; margin: 5px 0;">
                                            <input type="checkbox" name="selected_words[]" value="<?php echo $word->id; ?>"
                                                   <?php echo in_array($word->id, $current_selected_words) ? 'checked' : ''; ?>
                                                   class="word-checkbox">
                                            <strong><?php echo esc_html($word->word); ?></strong>
                                            <?php if ($word->category): ?>
                                                <span style="color: #666;">(<?php echo esc_html($word->category); ?>)</span>
                                            <?php endif; ?>
                                        </label>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                            <p class="description" id="selection-status"></p>
                        </td>
                    </tr>
                </table>
                
                <p class="submit">
                    <input type="submit" class="button button-primary" value="Save Mode Settings" id="save-mode-btn">
                </p>
            </form>
            
            <script>
            function toggleModeSettings() {
                const mode = document.querySelector('input[name="mode"]:checked').value;
                const wordCountRow = document.getElementById('word-count-row');
                const wordPickerRow = document.getElementById('word-picker-row');
                
                if (mode == '2') {
                    wordCountRow.style.display = 'table-row';
                    wordPickerRow.style.display = 'table-row';
                    updateWordPicker();
                } else {
                    wordCountRow.style.display = 'none';
                    wordPickerRow.style.display = 'none';
                }
            }
            
            function updateWordPicker() {
                const requiredCount = document.getElementById('word_count').value;
                document.getElementById('required-count').textContent = requiredCount;
                updateSelectionStatus();
            }
            
            function updateSelectionStatus() {
                const checkboxes = document.querySelectorAll('.word-checkbox:checked');
                const required = parseInt(document.getElementById('word_count').value);
                const selected = checkboxes.length;
                const status = document.getElementById('selection-status');
                const saveBtn = document.getElementById('save-mode-btn');
                
                if (document.querySelector('input[name="mode"]:checked').value == '1') {
                    saveBtn.disabled = false;
                    status.textContent = '';
                    return;
                }
                
                if (selected < required) {
                    status.innerHTML = '<span style="color: #d63638;">⚠️ Please select ' + (required - selected) + ' more word(s)</span>';
                    saveBtn.disabled = true;
                } else if (selected > required) {
                    status.innerHTML = '<span style="color: #d63638;">⚠️ Too many selected! Please unselect ' + (selected - required) + ' word(s)</span>';
                    saveBtn.disabled = true;
                } else {
                    status.innerHTML = '<span style="color: #00a32a;">✓ Perfect! ' + selected + ' word(s) selected</span>';
                    saveBtn.disabled = false;
                }
            }
            
            // Add listeners to checkboxes
            document.querySelectorAll('.word-checkbox').forEach(cb => {
                cb.addEventListener('change', updateSelectionStatus);
            });
            
            // Initialize on load
            updateSelectionStatus();
            </script>
            
            <hr style="margin: 30px 0;">
            
            <h2>Add New Word</h2>
            <form method="post" action="">
                <?php wp_nonce_field('mfsd_word_assoc_add_word'); ?>
                <input type="hidden" name="action" value="add_word">
                
                <table class="form-table">
                    <tr>
                        <th><label for="word">Word</label></th>
                        <td><input type="text" name="word" id="word" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th><label for="category">Category (optional)</label></th>
                        <td>
                            <input type="text" name="category" id="category" class="regular-text" list="existing-categories">
                            <datalist id="existing-categories">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo esc_attr($cat); ?>">
                                <?php endforeach; ?>
                            </datalist>
                        </td>
                    </tr>
                </table>
                
                <p class="submit">
                    <input type="submit" class="button button-primary" value="Add Word">
                </p>
            </form>
            
            <hr>
            
            <h2>Existing Words</h2>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Word</th>
                        <th>Category</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($words as $word): ?>
                       <tr style="<?php echo !$word->active ? 'opacity: 0.5;' : ''; ?>">
                            <td><strong><?php echo esc_html($word->word); ?></strong></td>
                            <td><?php echo esc_html($word->category ?: '—'); ?></td>
                            <td>
                                <span style="<?php echo $word->active ? 'color: green;' : 'color: gray;'; ?>">
                                    <?php echo $word->active ? '✓ Active' : '✗ Inactive'; ?>
                                </span>
                            </td>
                            <td>
                                <a href="?page=mfsd-word-assoc&toggle=<?php echo $word->id; ?>&_wpnonce=<?php echo wp_create_nonce('mfsd_word_assoc_toggle_' . $word->id); ?>" 
                                style="margin-right: 10px;">
                                    <?php echo $word->active ? 'Deactivate' : 'Activate'; ?>
                                </a>
                                |
                                <a href="?page=mfsd-word-assoc&delete=<?php echo $word->id; ?>&_wpnonce=<?php echo wp_create_nonce('mfsd_word_assoc_delete_' . $word->id); ?>" 
                                onclick="return confirm('Delete this word?')"
                                style="color: #a00; margin-left: 10px;">Delete</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <hr>
            
            <h2>Reset Student Answers</h2>
            <p class="description">
                Deletes a student's Word Association answers and resets their course progress for this task back to <em>not started</em>.
                Use this during testing or if a student needs to redo the activity.
            </p>
            <?php
            // Get students who have at least one association record
            $assoc_table = $wpdb->prefix . self::TBL_ASSOCIATIONS;
            $students_with_data = $wpdb->get_results(
                "SELECT DISTINCT a.user_id, u.display_name
                 FROM $assoc_table a
                 JOIN {$wpdb->users} u ON u.ID = a.user_id
                 ORDER BY u.display_name ASC"
            );
            ?>
            <?php if (empty($students_with_data)): ?>
                <p style="color:#999;">No students have completed any Word Associations yet.</p>
            <?php else: ?>
            <form method="post" action=""
                  onsubmit="return confirm('This will permanently delete all Word Association answers for this student and reset their progress. Are you sure?');">
                <?php wp_nonce_field('mfsd_word_assoc_reset_student'); ?>
                <input type="hidden" name="action" value="reset_student">

                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="reset_user_id">Select Student</label></th>
                        <td>
                            <select name="reset_user_id" id="reset_user_id" style="min-width:240px;">
                                <option value="">— select a student —</option>
                                <?php foreach ($students_with_data as $s): ?>
                                    <?php
                                    // Show how many associations they have
                                    $count = $wpdb->get_var($wpdb->prepare(
                                        "SELECT COUNT(*) FROM $assoc_table WHERE user_id = %d",
                                        $s->user_id
                                    ));
                                    // Show their current ordering status if available
                                    $order_status = '';
                                    if (function_exists('mfsd_get_task_status')) {
                                        $order_status = ' — ' . mfsd_get_task_status($s->user_id, 'word_association');
                                    }
                                    ?>
                                    <option value="<?php echo esc_attr($s->user_id); ?>">
                                        <?php echo esc_html($s->display_name); ?>
                                        (<?php echo $count; ?> association<?php echo $count != 1 ? 's' : ''; ?><?php echo esc_html($order_status); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                </table>

                <p class="submit">
                    <input type="submit" class="button button-secondary" value="Reset Selected Student"
                           style="color:#d63638; border-color:#d63638;">
                </p>
            </form>
            <?php endif; ?>

        </div>
        <?php
    }
    
}

// ─── DB MIGRATION — parent_ai_summary column ─────────────────────────────────
add_action( 'plugins_loaded', function() {
    global $wpdb;
    $table = $wpdb->prefix . 'mfsd_word_associations';
    $col = $wpdb->get_var(
        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = '{$table}'
         AND COLUMN_NAME = 'parent_ai_summary'"
    );
    if ( ! $col ) {
        $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `parent_ai_summary` TEXT NULL AFTER `ai_summary`" );
    }
} );

MFSD_Word_Association::instance();

/* 4.0.0 (#16): Steve's prompts need the Content service. A warning only (no fallback code, as 24l). */
add_action( 'admin_notices', function () {
    if ( function_exists( 'mfsd_content_result' ) || ! current_user_can( 'activate_plugins' ) ) return;
    echo '<div class="notice notice-error"><p><strong>Word Association needs MFSD Content 1.1.0 or later, active.</strong> '
        . 'Until then Steve\'s prompts get no student name or age, and other tasks can\'t see Word Association results.</p></div>';
} );

// ─── STEVEGPT INTEGRATION SLOTS ──────────────────────────────────────────────
// Register three new chatbot slots with SteveGPT. The existing summary slot
// (mfsd_stevegpt_map_word_association_summary) is hardcoded in SteveGPT core —
// do NOT add it here.

add_filter( 'stevegpt_plugin_integration_slots', function( array $slots ): array {
    $slots[] = [
        'plugin'    => 'Word Association',
        'role'      => 'Student chatbot',
        'option'    => MFSD_Word_Association::MAP_CHAT,
        'tokens'    => [],
        'task_slug' => MFSD_Word_Association::TASK_SLUG,
    ];
    $slots[] = [ // 4.0.0: one summary over every word; the prompt is built in PHP (no tokens)
        'plugin'    => 'Word Association',
        'role'      => 'Parent summary',
        'option'    => MFSD_Word_Association::MAP_PARENT,
        'tokens'    => [],
        'task_slug' => MFSD_Word_Association::TASK_SLUG,
        'audience'  => 'parent',
    ];
    $slots[] = [
        'plugin'    => 'Word Association',
        'role'      => 'Parent chatbot',
        'option'    => MFSD_Word_Association::MAP_PARENT_CHAT,
        'tokens'    => [],
        'task_slug' => MFSD_Word_Association::TASK_SLUG,
        'audience'  => 'parent',
    ];
    return $slots;
} );