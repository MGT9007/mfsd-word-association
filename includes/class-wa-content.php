<?php
/**
 * Word Association 4.0.0 (#16) — safeguarding, Steve's whole-task parent summary and what this task shares
 * with the Content service (mfsd-content). Week 1 retrofits spec §1, §3.
 *
 * Rows are wp_mfsd_word_associations rows (arrays): id, word, association_1..3, ai_summary, created_at.
 * Each answer's safeguarding source_ref is 'wa:<row id>:<1-3>'.
 *
 * Pure part (tests/test-content.php), no WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class MFSD_WA_Content {

    const MAX_LEN     = 60;
    const MASK        = '(not shown)';
    const MASK_PARENT = 'This answer is being looked at';
    const HELD_BACK   = "Steve's reply to this word is being looked at and will appear here once it has been checked.";
    const SEVERITY_ORDER = array( '' => 0, 'concern' => 1, 'urgent' => 2, 'moderation' => 3 );

    public static function ref( int $row_id, int $n ): string {
        return 'wa:' . $row_id . ':' . $n;
    }

    /** One answer, trimmed to MAX_LEN characters. */
    public static function trim_answer( string $text ): string {
        $text = trim( $text );
        return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_LEN ) : substr( $text, 0, self::MAX_LEN );
    }

    /** Refs with an unreleased MODERATION flag: their words never reach a parent. */
    public static function withheld_refs( array $flags ): array {
        $out = array();
        foreach ( $flags as $f ) {
            if ( ( $f['severity'] ?? '' ) === 'moderation' && empty( $f['released_at'] ) && (string) ( $f['source_ref'] ?? '' ) !== '' ) {
                $out[ (string) $f['source_ref'] ] = true;
            }
        }
        return array_keys( $out );
    }

    /** Refs with ANY flag: left out of the Content section (as Wider Interests). */
    public static function flagged_refs( array $flags ): array {
        $out = array();
        foreach ( $flags as $f ) {
            $r = (string) ( $f['source_ref'] ?? '' );
            if ( $r !== '' ) $out[ $r ] = true;
        }
        return array_keys( $out );
    }

    public static function max_severity( array $severities ): string {
        $best = '';
        foreach ( $severities as $s ) {
            $s = (string) $s;
            if ( ( self::SEVERITY_ORDER[ $s ] ?? 0 ) > self::SEVERITY_ORDER[ $best ] ) $best = $s;
        }
        return $best;
    }

    /** [ n => answer ] for a row, hidden answers replaced by $mask; blanks kept as ''. */
    private static function answers( array $row, array $hidden_refs, string $mask ): array {
        $out = array();
        for ( $n = 1; $n <= 3; $n++ ) {
            $a = trim( (string) ( $row[ 'association_' . $n ] ?? '' ) );
            $out[ $n ] = ( $a !== '' && in_array( self::ref( (int) ( $row['id'] ?? 0 ), $n ), $hidden_refs, true ) ) ? $mask : $a;
        }
        return $out;
    }

    /** Rows for a parent: hidden answers replaced, and Steve's reply to that word held back (it may quote it). */
    public static function mask_rows( array $rows, array $hidden_refs, string $mask = self::MASK_PARENT ): array {
        foreach ( $rows as $i => $row ) {
            $ans = self::answers( $row, $hidden_refs, $mask );
            $hit = false;
            foreach ( $ans as $n => $a ) {
                if ( $a === $mask && trim( (string) ( $row[ 'association_' . $n ] ?? '' ) ) !== $mask ) { $hit = true; $rows[ $i ][ 'association_' . $n ] = $mask; }
            }
            if ( $hit ) $rows[ $i ]['ai_summary'] = self::HELD_BACK;
        }
        return $rows;
    }

    /** The Content service section, newest word first; flagged answers are never carried. */
    public static function section( array $rows, array $flagged_refs = array() ): ?array {
        $words = array();
        foreach ( $rows as $row ) {
            $theirs = array();
            foreach ( self::answers( $row, $flagged_refs, "\0" ) as $a ) {
                if ( $a !== '' && $a !== "\0" ) $theirs[] = $a;
            }
            if ( ! $theirs ) continue;
            $words[] = array( 'word' => (string) ( $row['word'] ?? '' ), 'their_words' => $theirs );
        }
        return $words ? array( 'words' => $words ) : null;
    }

    /** '"Team" → friends, (not shown), goals' per word. */
    public static function word_lines( array $rows, array $hidden_refs, string $mask = self::MASK ): array {
        $lines = array();
        foreach ( $rows as $row ) {
            $ans = array_values( array_filter( self::answers( $row, $hidden_refs, $mask ), 'strlen' ) );
            if ( ! $ans ) continue;
            $lines[] = '"' . ( $row['word'] ?? '' ) . '" → ' . implode( ', ', $ans );
        }
        return $lines;
    }

    /** Steve's Parent view prompt: one summary over every word (Mark, 7 Dec 2026). */
    public static function parent_prompt( string $child, ?int $age, array $rows, array $withheld_refs, bool $has_flags ): string {
        $p  = "This is for the PARENT or carer of {$child}" . ( $age ? ", aged {$age}" : '' ) . ". ";
        $p .= "Write in clear, warm adult language (not student language), UK English, about 250 words. ";
        $p .= "Don't assume anything about family structure, money or circumstances.\n\n";
        $p .= "Their child has done Word Association: they see a word and type the first three words that come to mind, against a short timer. "
            . "Quick answers show what a word means to them right now; it is a light snapshot, never a diagnosis.\n\n";
        $p .= "THEIR WORDS (newest first):\n" . implode( "\n", self::word_lines( $rows, $withheld_refs ) ) . "\n\n";
        $p .= "Use these section markers, in this order:\n";
        if ( $has_flags ) $p .= "[SECTION:Something to be aware of] (ALWAYS FIRST — follow the safeguarding instructions below)\n";
        $p .= "[SECTION:What their words tell you] — themes across the words: what they value, notice or care about\n";
        $p .= "[SECTION:Conversation starters] — 3 open questions that use their own words\n";
        $p .= "[SECTION:How you can help] — one or two small, low-cost ideas for the week\n";
        $p .= "Sign off \"- Steve\". Then on a final line output PARENT_NOTE: followed by one line for the parent about any concern, or PARENT_NOTE: none";
        return $p;
    }

    /** The child's own chat context (review S1): withheld answers masked, so Steve can't repeat them. */
    public static function child_chat_context( string $child, array $rows, array $flags ): string {
        return self::chat_context( $child, $rows, self::withheld_refs( $flags ), false );
    }

    /** Chat context (safe in a shortcode attribute). For a parent, withheld answers are masked. */
    public static function chat_context( string $child, array $rows, array $hidden_refs, bool $for_parent ): string {
        $lines = self::word_lines( array_slice( $rows, 0, 10 ), $hidden_refs );
        if ( ! $lines ) return '';
        $text = $for_parent
            ? "You are talking with the parent or carer of {$child} about {$child}'s Word Association answers. "
            : "{$child}'s Word Association answers. ";
        $text .= 'Each prompt word, then the three words they typed: ' . implode( '; ', $lines ) . '.';
        $text = str_replace( array( '"', '[', ']', "\r", "\n" ), array( '', '', '', '', ' ' ), $text );
        return trim( preg_replace( '/\s+/', ' ', $text ) );
    }
}
