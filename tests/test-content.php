<?php
/** Word Association 4.0.0 (#16): safeguarding, whole-task parent summary and Context section — pure parts. */

function wa_row( int $id, string $word, array $a, string $summary = 'Steve says hi' ): array {
    return array( 'id' => $id, 'word' => $word, 'association_1' => $a[0], 'association_2' => $a[1] ?? '', 'association_3' => $a[2] ?? '',
        'ai_summary' => $summary, 'time_taken' => 12, 'created_at' => '2026-12-07 10:00:00' );
}

t( 'ref names the row and position', function () {
    eq( MFSD_WA_Content::ref( 42, 3 ), 'wa:42:3' );
} );

t( 'answers trimmed to 60 characters', function () {
    eq( MFSD_WA_Content::trim_answer( '  ' . str_repeat( 'a', 70 ) . ' ' ), str_repeat( 'a', 60 ) );
    eq( MFSD_WA_Content::trim_answer( 'brave' ), 'brave' );
} );

t( 'withheld refs: unreleased moderation only; flagged refs: any', function () {
    $flags = array(
        array( 'source_ref' => 'wa:1:2', 'severity' => 'moderation', 'released_at' => null ),
        array( 'source_ref' => 'wa:1:3', 'severity' => 'moderation', 'released_at' => '2026-12-01' ),
        array( 'source_ref' => 'wa:2:1', 'severity' => 'concern', 'released_at' => null ),
    );
    eq( MFSD_WA_Content::withheld_refs( $flags ), array( 'wa:1:2' ) );
    eq( MFSD_WA_Content::flagged_refs( $flags ), array( 'wa:1:2', 'wa:1:3', 'wa:2:1' ) );
} );

t( 'severity order: moderation > urgent > concern', function () {
    eq( MFSD_WA_Content::max_severity( array( 'concern', 'urgent' ) ), 'urgent' );
    eq( MFSD_WA_Content::max_severity( array() ), '' );
} );

t( 'mask rows: hidden answer and Steve\'s reply to that word held back', function () {
    $rows = MFSD_WA_Content::mask_rows( array( wa_row( 1, 'Team', array( 'friends', 'badword', 'goals' ) ), wa_row( 2, 'Brave', array( 'lion', 'hero', 'fire' ) ) ), array( 'wa:1:2' ) );
    eq( $rows[0]['association_2'], 'This answer is being looked at' );
    eq( $rows[0]['association_1'], 'friends' );
    eq( strpos( $rows[0]['ai_summary'], 'Steve says hi' ), false, 'reply held back' );
    eq( $rows[1]['ai_summary'], 'Steve says hi', 'other words untouched' );
} );

t( 'section: newest first, flagged answers dropped, blanks skipped', function () {
    $s = MFSD_WA_Content::section( array( wa_row( 2, 'Brave', array( 'lion', '', 'fire' ) ), wa_row( 1, 'Team', array( 'friends', 'badword', 'goals' ) ) ), array( 'wa:1:2' ) );
    eq( $s, array( 'words' => array(
        array( 'word' => 'Brave', 'their_words' => array( 'lion', 'fire' ) ),
        array( 'word' => 'Team', 'their_words' => array( 'friends', 'goals' ) ),
    ) ) );
    eq( MFSD_WA_Content::section( array() ), null );
} );

t( 'parent prompt: one summary over every word, masked, flags first', function () {
    $p = MFSD_WA_Content::parent_prompt( 'Sam', 13, array( wa_row( 2, 'Brave', array( 'lion', 'hero', 'fire' ) ), wa_row( 1, 'Team', array( 'friends', 'secretword', 'goals' ) ) ), array( 'wa:1:2' ), true );
    hasnt( $p, 'secretword' );
    has( $p, '(not shown)' );
    has( $p, 'PARENT or carer of Sam, aged 13' );
    has( $p, '"Brave" → lion, hero, fire' );
    has( $p, '"Team" → friends, (not shown), goals' );
    eq( strpos( $p, '[SECTION:Something to be aware of]' ) < strpos( $p, '[SECTION:What their words tell you]' ), true );
    has( $p, 'PARENT_NOTE:' );
} );

t( 'parent prompt without flags has no concern section', function () {
    $p = MFSD_WA_Content::parent_prompt( 'Sam', null, array( wa_row( 1, 'Team', array( 'a', 'b', 'c' ) ) ), array(), false );
    hasnt( $p, 'Something to be aware of' );
    hasnt( $p, 'aged' );
} );

t( 'chat context: child sees own words; parent context masked', function () {
    $rows = array( wa_row( 1, 'Team', array( 'friends', 'secretword', 'goals' ) ) );
    has( MFSD_WA_Content::chat_context( 'Sam', $rows, array(), false ), 'secretword' );
    $pc = MFSD_WA_Content::chat_context( 'Sam', $rows, array( 'wa:1:2' ), true );
    hasnt( $pc, 'secretword' );
    hasnt( $pc, '"' );
    hasnt( $pc, '[' );
    has( $pc, 'parent' );
} );

t( 'child chat context masks withheld answers from the flags (review S1)', function () {
    $rows  = array( wa_row( 1, 'Team', array( 'friends', 'secretword', 'goals' ) ) );
    $flags = array( array( 'source_ref' => 'wa:1:2', 'severity' => 'moderation', 'released_at' => null ) );
    $c = MFSD_WA_Content::child_chat_context( 'Sam', $rows, $flags );
    hasnt( $c, 'secretword' );
    has( $c, 'friends' );
    has( MFSD_WA_Content::child_chat_context( 'Sam', $rows, array() ), 'secretword' );
} );
