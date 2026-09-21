<?php
/**
 * HTS Author Schema — données auteur E-E-A-T pour le JSON-LD.
 *
 * Ce fichier porte DEUX classes (contrainte de budget du plugin gratuit) :
 *   - HTS_Author_Schema_Migration : harmonise les meta_keys (canonique + legacy).
 *   - HTS_Author_Schema           : champs de profil + construction du JSON-LD Person.
 *
 * sameAs est construit UNIQUEMENT depuis les métas utilisateur (aucune source externe).
 * PHP 7.4 compatible.
 *
 * @since 3.17.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * HTS Author Schema Migration -- Harmonizes meta_keys with hts_author_* prefix.
 * Reads from canonical keys first, falls back to legacy keys.
 * Appelée par class-hts-schema-markup.php (enrich_person_entity).
 *
 * @since 3.20.1
 */
class HTSFree_Author_Schema_Migration {

    private static $map = null;

    public static function get_meta_key_map() {
        if ( self::$map !== null ) return self::$map;
        self::$map = array(
            'job_title'         => array( 'canonical' => 'hts_author_job_title',         'legacy' => array( 'hts_job_title' ) ),
            'bio'               => array( 'canonical' => 'description',                   'legacy' => array( 'hts_author_bio' ) ),
            'knows_about'       => array( 'canonical' => 'hts_author_knows_about',       'legacy' => array( 'hts_knows_about' ) ),
            'works_for'         => array( 'canonical' => 'hts_author_works_for',         'legacy' => array( 'hts_organization' ) ),
            'alumni_of'         => array( 'canonical' => 'hts_author_alumni_of',         'legacy' => array() ),
            'linkedin_url'      => array( 'canonical' => 'hts_author_linkedin_url',      'legacy' => array( 'hts_linkedin' ) ),
            'twitter_url'       => array( 'canonical' => 'hts_author_twitter_url',       'legacy' => array( 'hts_twitter' ) ),
            'wikipedia_url'     => array( 'canonical' => 'hts_author_wikipedia_url',     'legacy' => array() ),
            'wikidata_id'       => array( 'canonical' => 'hts_author_wikidata_id',       'legacy' => array() ),
            'orcid_id'          => array( 'canonical' => 'hts_author_orcid_id',          'legacy' => array() ),
            'googlescholar_url' => array( 'canonical' => 'hts_author_googlescholar_url', 'legacy' => array() ),
            'github_url'        => array( 'canonical' => 'hts_author_github_url',        'legacy' => array() ),
            'youtube_url'       => array( 'canonical' => 'hts_author_youtube_url',       'legacy' => array() ),
        );
        return self::$map;
    }

    /**
     * Read a field: canonical first, then legacy fallback.
     */
    public static function get_field( $user_id, $field_key ) {
        $map = self::get_meta_key_map();
        if ( ! isset( $map[ $field_key ] ) ) return '';
        $cfg = $map[ $field_key ];
        $value = get_user_meta( $user_id, $cfg['canonical'], true );
        if ( ! empty( $value ) ) return $value;
        foreach ( $cfg['legacy'] as $legacy_key ) {
            $value = get_user_meta( $user_id, $legacy_key, true );
            if ( ! empty( $value ) ) return $value;
        }
        return '';
    }

    /**
     * Write a field to canonical key.
     */
    public static function set_field( $user_id, $field_key, $value ) {
        $map = self::get_meta_key_map();
        if ( ! isset( $map[ $field_key ] ) ) return false;
        return update_user_meta( $user_id, $map[ $field_key ]['canonical'], $value );
    }

    /**
     * Get the canonical meta_key for a field.
     */
    public static function get_canonical_key( $field_key ) {
        $map = self::get_meta_key_map();
        return isset( $map[ $field_key ] ) ? $map[ $field_key ]['canonical'] : '';
    }

    /**
     * Migrate legacy meta to canonical keys for all users.
     */
    public static function migrate_legacy_meta() {
        $map = self::get_meta_key_map();
        $users = get_users( array( 'fields' => 'ID' ) );
        $migrated = 0;

        foreach ( $users as $user_id ) {
            foreach ( $map as $key => $cfg ) {
                if ( $cfg['canonical'] === 'description' ) continue; // WP core, don't migrate
                $canonical_value = get_user_meta( $user_id, $cfg['canonical'], true );
                if ( ! empty( $canonical_value ) ) continue;
                foreach ( $cfg['legacy'] as $legacy_key ) {
                    $legacy_value = get_user_meta( $user_id, $legacy_key, true );
                    if ( ! empty( $legacy_value ) ) {
                        update_user_meta( $user_id, $cfg['canonical'], $legacy_value );
                        $migrated++;
                        break;
                    }
                }
            }
        }

        update_option( 'htsfree_author_meta_migrated_to', '3.20.1', false );

        if ( function_exists( 'htsfree_add_log' ) && $migrated > 0 ) {
            htsfree_add_log( sprintf( 'v3.20.1 Author meta migration: %d fields migrated to canonical keys', $migrated ), 'info', 'author-schema' );
        }

        return $migrated;
    }
}

class HTSFree_Author_Schema {

    public function init() {
        add_action( 'show_user_profile', array( $this, 'render_profile_fields' ) );
        add_action( 'edit_user_profile', array( $this, 'render_profile_fields' ) );
        add_action( 'personal_options_update', array( $this, 'save_profile_fields' ) );
        add_action( 'edit_user_profile_update', array( $this, 'save_profile_fields' ) );
    }

    public function render_profile_fields( $user ) {
        $fields = self::get_author_data( $user->ID );
        ?>
        <?php
        /*
         * ⛔ CES LIBELLES DOIVENT RESTER TRADUISIBLES.
         *
         * Ils etaient en dur, en anglais, jusqu'a la 1.1.6. C'etait peu visible
         * tant que personne ne trouvait cet ecran ; la carte « Premieres etapes »
         * y envoie desormais explicitement (« Completez votre fiche auteur »).
         * Un utilisateur francais cliquait donc une etape en francais pour
         * atterrir sur un formulaire en anglais.
         *
         * Les noms propres (LinkedIn, Wikidata, ORCID, GitHub, Google Scholar)
         * restent tels quels DANS la chaine traduisible : c'est au traducteur de
         * decider ce qui s'adapte, pas au code de decider a sa place.
         */
        ?>
        <h3><?php esc_html_e( 'Hack The SEO, author E-E-A-T schema', 'hack-the-seo' ); ?></h3>
        <table class="form-table">
            <tr><th><label for="hts_job_title"><?php esc_html_e( 'Job title', 'hack-the-seo' ); ?></label></th>
                <td><input type="text" name="hts_job_title" id="hts_job_title" value="<?php echo esc_attr( $fields['job_title'] ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="hts_organization"><?php esc_html_e( 'Organization', 'hack-the-seo' ); ?></label></th>
                <td><input type="text" name="hts_organization" id="hts_organization" value="<?php echo esc_attr( $fields['organization'] ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="hts_knows_about"><?php esc_html_e( 'Expertise (comma-separated)', 'hack-the-seo' ); ?></label></th>
                <td><input type="text" name="hts_knows_about" id="hts_knows_about" value="<?php echo esc_attr( $fields['knows_about_raw'] ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="hts_linkedin"><?php esc_html_e( 'LinkedIn URL', 'hack-the-seo' ); ?></label></th>
                <td><input type="url" name="hts_linkedin" id="hts_linkedin" value="<?php echo esc_url( $fields['linkedin'] ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="hts_twitter"><?php esc_html_e( 'Twitter/X URL', 'hack-the-seo' ); ?></label></th>
                <td><input type="url" name="hts_twitter" id="hts_twitter" value="<?php echo esc_url( $fields['twitter'] ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="hts_author_wikipedia_url"><?php esc_html_e( 'Wikipedia URL', 'hack-the-seo' ); ?></label></th>
                <td><input type="url" name="hts_author_wikipedia_url" id="hts_author_wikipedia_url" value="<?php echo esc_url( get_user_meta( $user->ID, 'hts_author_wikipedia_url', true ) ); ?>" class="regular-text" placeholder="https://fr.wikipedia.org/wiki/..."></td></tr>
            <tr><th><label for="hts_author_wikidata_id"><?php esc_html_e( 'Wikidata ID', 'hack-the-seo' ); ?></label></th>
                <td><input type="text" name="hts_author_wikidata_id" id="hts_author_wikidata_id" value="<?php echo esc_attr( get_user_meta( $user->ID, 'hts_author_wikidata_id', true ) ); ?>" class="regular-text" placeholder="Q12345"></td></tr>
            <tr><th><label for="hts_author_orcid_id"><?php esc_html_e( 'ORCID ID', 'hack-the-seo' ); ?></label></th>
                <td><input type="text" name="hts_author_orcid_id" id="hts_author_orcid_id" value="<?php echo esc_attr( get_user_meta( $user->ID, 'hts_author_orcid_id', true ) ); ?>" class="regular-text" placeholder="0000-0000-0000-0000"></td></tr>
            <tr><th><label for="hts_author_googlescholar_url"><?php esc_html_e( 'Google Scholar URL', 'hack-the-seo' ); ?></label></th>
                <td><input type="url" name="hts_author_googlescholar_url" id="hts_author_googlescholar_url" value="<?php echo esc_url( get_user_meta( $user->ID, 'hts_author_googlescholar_url', true ) ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="hts_author_github_url"><?php esc_html_e( 'GitHub URL', 'hack-the-seo' ); ?></label></th>
                <td><input type="url" name="hts_author_github_url" id="hts_author_github_url" value="<?php echo esc_url( get_user_meta( $user->ID, 'hts_author_github_url', true ) ); ?>" class="regular-text"></td></tr>
        </table>
        <?php
    }

    public function save_profile_fields( $user_id ) {
        if ( ! current_user_can( 'edit_user', $user_id ) ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Runs on personal_options_update/edit_user_profile_update; WordPress core already verified the update-user_{$user_id} nonce before this hook, and current_user_can('edit_user', $user_id) is checked at the top of the handler.
        update_user_meta( $user_id, 'hts_job_title', sanitize_text_field( wp_unslash( $_POST['hts_job_title'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_organization', sanitize_text_field( wp_unslash( $_POST['hts_organization'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_knows_about', sanitize_text_field( wp_unslash( $_POST['hts_knows_about'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_linkedin', esc_url_raw( wp_unslash( $_POST['hts_linkedin'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_twitter', esc_url_raw( wp_unslash( $_POST['hts_twitter'] ?? '' ) ) );
        // v3.20.0: Knowledge Graph fields
        update_user_meta( $user_id, 'hts_author_wikipedia_url', esc_url_raw( wp_unslash( $_POST['hts_author_wikipedia_url'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_author_wikidata_id', sanitize_text_field( wp_unslash( $_POST['hts_author_wikidata_id'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_author_orcid_id', sanitize_text_field( wp_unslash( $_POST['hts_author_orcid_id'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_author_googlescholar_url', esc_url_raw( wp_unslash( $_POST['hts_author_googlescholar_url'] ?? '' ) ) );
        update_user_meta( $user_id, 'hts_author_github_url', esc_url_raw( wp_unslash( $_POST['hts_author_github_url'] ?? '' ) ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    /**
     * sameAs — construit UNIQUEMENT depuis les métas utilisateur.
     * On ne renvoie que ce que l'utilisateur a saisi ; ORCID et Wikidata sont
     * des IDs saisis, convertis en leur URL canonique (même sameAs E-E-A-T que
     * la version Pro, 100 % local, aucune URL inventée).
     * Publique : le graphe front (enrich_person_entity) doit émettre le même
     * sameAs que l'audit admin.
     *
     * @return array Liste d'URL uniques.
     */
    public static function get_author_same_as( $user_id ) {
        $urls = array();
        foreach ( array( 'linkedin_url', 'twitter_url', 'wikipedia_url', 'googlescholar_url', 'github_url', 'youtube_url' ) as $key ) {
            $val = HTSFree_Author_Schema_Migration::get_field( $user_id, $key );
            if ( ! empty( $val ) ) $urls[] = esc_url_raw( $val );
        }
        $orcid = HTSFree_Author_Schema_Migration::get_field( $user_id, 'orcid_id' );
        if ( ! empty( $orcid ) ) $urls[] = esc_url_raw( 'https://orcid.org/' . trim( (string) $orcid ) );
        $wikidata = HTSFree_Author_Schema_Migration::get_field( $user_id, 'wikidata_id' );
        if ( ! empty( $wikidata ) ) $urls[] = esc_url_raw( 'https://www.wikidata.org/wiki/' . trim( (string) $wikidata ) );
        return array_values( array_unique( array_filter( $urls ) ) );
    }

    private static function build_same_as( $user_id ) {
        return self::get_author_same_as( $user_id );
    }

    public static function get_author_data( $user_id ) {
        $user = get_userdata( $user_id );
        if ( ! $user ) return array();

        // v3.20.1: Use Migration helper for consistent meta key reading
        $job_title = HTSFree_Author_Schema_Migration::get_field( $user_id, 'job_title' );
        $org       = HTSFree_Author_Schema_Migration::get_field( $user_id, 'works_for' );
        $knows_raw = HTSFree_Author_Schema_Migration::get_field( $user_id, 'knows_about' );
        $linkedin  = HTSFree_Author_Schema_Migration::get_field( $user_id, 'linkedin_url' );
        $twitter   = HTSFree_Author_Schema_Migration::get_field( $user_id, 'twitter_url' );

        $knows_about = array_filter( array_map( 'trim', explode( ',', (string) $knows_raw ) ) );

        return array(
            'user_id'        => $user_id,
            'name'           => $user->display_name,
            'url'            => get_author_posts_url( $user_id ),
            'image'          => get_avatar_url( $user_id, array( 'size' => 256 ) ),
            'bio'            => get_user_meta( $user_id, 'description', true ),
            'job_title'      => $job_title ?: '',
            'organization'   => $org ?: get_bloginfo( 'name' ),
            'knows_about'    => $knows_about,
            'knows_about_raw' => (string) $knows_raw,
            'linkedin'       => $linkedin ?: '',
            'twitter'        => $twitter ?: '',
            'same_as'        => self::build_same_as( $user_id ),
        );
    }

    public static function build_jsonld_author( $user_id ) {
        $d = self::get_author_data( $user_id );
        if ( empty( $d ) ) return null;

        $author = array(
            '@type' => 'Person',
            'name'  => $d['name'],
            'url'   => $d['url'],
        );
        if ( $d['image'] ) $author['image'] = $d['image'];
        if ( $d['job_title'] ) $author['jobTitle'] = $d['job_title'];
        if ( $d['organization'] ) {
            $author['worksFor'] = array( '@type' => 'Organization', 'name' => $d['organization'] );
        }
        if ( ! empty( $d['knows_about'] ) ) $author['knowsAbout'] = $d['knows_about'];
        if ( ! empty( $d['same_as'] ) ) $author['sameAs'] = $d['same_as'];

        return $author;
    }

    public static function audit_author( $user_id ) {
        $d = self::get_author_data( $user_id );
        if ( empty( $d ) ) return array( 'error' => 'user_not_found' );

        $score = 0;
        if ( ! empty( $d['name'] ) ) $score += 15;
        if ( ! empty( $d['bio'] ) && mb_strlen( $d['bio'] ) > 50 ) $score += 15;
        if ( ! empty( $d['job_title'] ) ) $score += 15;
        if ( ! empty( $d['organization'] ) ) $score += 10;
        if ( ! empty( $d['knows_about'] ) ) $score += 15;
        if ( ! empty( $d['linkedin'] ) ) $score += 15;
        if ( ! empty( $d['twitter'] ) ) $score += 5;
        if ( ! empty( $d['image'] ) ) $score += 10;

        $post_count = count_user_posts( $user_id, array( 'post', 'page' ), true );

        $missing = array();
        if ( empty( $d['job_title'] ) ) $missing[] = 'jobTitle';
        if ( empty( $d['bio'] ) || mb_strlen( $d['bio'] ) < 50 ) $missing[] = 'bio (min 50 chars)';
        if ( empty( $d['knows_about'] ) ) $missing[] = 'knowsAbout';
        if ( empty( $d['linkedin'] ) ) $missing[] = 'sameAs (LinkedIn)';

        return array(
            'user_id'          => $user_id,
            'name'             => $d['name'],
            'eeat_score'       => min( 100, $score ),
            'published_posts'  => $post_count,
            'profile_complete' => empty( $missing ),
            'missing_fields'   => $missing,
            'jsonld_preview'   => self::build_jsonld_author( $user_id ),
        );
    }
}
