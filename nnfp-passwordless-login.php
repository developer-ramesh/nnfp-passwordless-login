<?php
/**
 * Plugin Name: NNFP – Passwordless Email OTP Login
 * Plugin URI:  https://wordpress.org/plugins/nnfp-passwordless-login/
 * Description: Secure passwordless login and registration using email-based one-time passwords (OTP).
 * Version:     1.0.0
 * Author:      Ramesh Kumar
 * Author URI:  https://in.linkedin.com/in/developer-ramesh
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 5.8
 * Tested up to: 6.9
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'NNFP_VERSION', '1.0.0' );

class NNFP_Plugin {

    public function __construct() {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_files' ] );

        add_shortcode( 'nnfp_login_button', [ $this, 'login_button' ] );
        add_shortcode( 'nnfp_login_form', [ $this, 'login_page' ] );
        add_shortcode( 'nnfp_registration_form', [ $this, 'registration_form' ] );
        add_shortcode( 'nnfp_register_popup_button', [ $this, 'register_button_popup' ] );

        add_action( 'wp_ajax_nopriv_nnfp_send_otp', [ $this, 'ajax_send_otp' ] );
        add_action( 'wp_ajax_nnfp_send_otp', [ $this, 'ajax_send_otp' ] );

        add_action( 'wp_ajax_nopriv_nnfp_verify_otp', [ $this, 'ajax_verify_otp' ] );
        add_action( 'wp_ajax_nnfp_verify_otp', [ $this, 'ajax_verify_otp' ] );

        add_filter( 'render_block', [ $this, 'inject_login_into_first_navigation_only' ], 9, 2 );
    }

    private function maybe_start_session() {
        if ( ! session_id() ) {
            session_start();
        }
    }

    public function enqueue_files() {
        wp_enqueue_style(
            'nnfp-style',
            plugin_dir_url( __FILE__ ) . 'assets/css/nnfp-style.css',
            [],
            NNFP_VERSION
        );

        wp_enqueue_script(
            'nnfp-script',
            plugin_dir_url( __FILE__ ) . 'assets/js/nnfp-script.js',
            [ 'jquery' ],
            NNFP_VERSION,
            true
        );

        wp_localize_script(
            'nnfp-script',
            'nnfp_data',
            [
                'ajaxurl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'nnfp_nonce' ),
            ]
        );
    }

    public function login_button() {
        if ( is_user_logged_in() ) {
            return '<a class="nnfp-logout-link" href="' . esc_url( wp_logout_url( home_url() ) ) . '">Logout</a>';
        }

        return '<button class="nnfp-open-login">Login</button>';
    }

    public function login_page() {
        return '<div id="nnfp-page-login"></div>';
    }

    public function registration_form() {
        ob_start(); ?>
        <div class="nnfp-inline-wrap">
            <h3 class="nnfp-title">Registration</h3>
            <label>Email <span class="nnfp-required-field">*</span></label>
            <input type="email" class="nnfp-input nnfp-register-email" placeholder="Enter Email" />
            <button class="nnfp-btn nnfp-send-register-otp">Submit</button>
            <div class="nnfp-register-status"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function register_button_popup() {
        return '<button class="nnfp-open-register-popup">Registration</button>';
    }

    public function ajax_send_otp() {
        check_ajax_referer( 'nnfp_nonce', 'nonce' );
        $this->maybe_start_session();

        $email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

        if ( ! is_email( $email ) ) {
            wp_send_json_error( 'Invalid email address.' );
        }

        if ( ! email_exists( $email ) ) {
            $user_id = wp_create_user( $email, wp_generate_password(), $email );

            if ( ! is_wp_error( $user_id ) ) {
                $user = new WP_User( $user_id );
                $user->set_role( get_option( 'default_role', 'subscriber' ) );
            }
        }

        $_SESSION['nnfp_otp']    = wp_rand( 100000, 999999 );
        $_SESSION['nnfp_email']  = $email;
        $_SESSION['nnfp_expire'] = time() + 60;

        wp_mail(
            $email,
            'Your OTP Code',
            'Your OTP is: ' . esc_html( $_SESSION['nnfp_otp'] )
        );

        wp_send_json_success( [ 'seconds_left' => 60 ] );
    }

    public function ajax_verify_otp() {
        check_ajax_referer( 'nnfp_nonce', 'nonce' );
        $this->maybe_start_session();

        $code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

        if (
            empty( $_SESSION['nnfp_otp'] ) ||
            time() > absint( $_SESSION['nnfp_expire'] ) ||
            $code !== (string) $_SESSION['nnfp_otp']
        ) {
            wp_send_json_error( 'Invalid or expired OTP.' );
        }

        $email = sanitize_email( $_SESSION['nnfp_email'] );
        $user  = get_user_by( 'email', $email );

        if ( ! $user ) {
            wp_send_json_error( 'User not found.' );
        }

        wp_set_auth_cookie( $user->ID, true );

        $acf_data = isset( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : [];

        if ( is_array( $acf_data ) && function_exists( 'update_field' ) ) {
            foreach ( $acf_data as $field_key => $value ) {

                $field_key = sanitize_text_field( $field_key );

                if ( ! preg_match( '/^field_[a-zA-Z0-9]+$/', $field_key ) ) {
                    continue;
                }

                $clean_value = is_array( $value )
                    ? array_map( 'sanitize_text_field', $value )
                    : sanitize_text_field( $value );

                update_field( $field_key, $clean_value, 'user_' . absint( $user->ID ) );
            }
        }

        wp_send_json_success();
    }

    public function inject_login_into_first_navigation_only( $content, $block ) {
        static $done = false;

        if ( $done || is_admin() || empty( $block['blockName'] ) ) {
            return $content;
        }

        if ( 'core/navigation' !== $block['blockName'] || strpos( $content, '<ul' ) === false ) {
            return $content;
        }

        $done = true;

        $item = is_user_logged_in()
            ? '<li class="wp-block-navigation-item"><a href="' . esc_url( wp_logout_url( home_url() ) ) . '">Logout</a></li>'
            : '<li class="wp-block-navigation-item"><a href="#" class="nnfp-open-login">Login</a></li>';

        return preg_replace( '/(<\/ul>)/', $item . '$1', $content, 1 );
    }
}

new NNFP_Plugin();