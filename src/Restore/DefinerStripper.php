<?php

declare(strict_types=1);

namespace Ahmednour\StreamBackup\Restore;

/**
 * Strips `DEFINER=...` clauses from mysqldump DDL statements.
 *
 * mysqldump embeds a `DEFINER=\`user\`@\`host\`` clause in every view,
 * procedure, function, trigger and event it exports. Restoring such a dump
 * under a MySQL user that lacks the SUPER or SET_USER_ID privilege (common on
 * managed cloud MySQL — RDS, DigitalOcean Spaces DB, shared hosting) fails
 * with error 1227. Removing the clause makes the object re-create with the
 * restore user as its definer, which is always permitted.
 *
 * This class is pure and stateless: it transforms a single SQL statement
 * string with no side effects, making it trivial to unit-test.
 */
final class DefinerStripper
{
    /** A quoted or bare user or host name. Quoted names may contain spaces. */
    private const NAME = '(?:`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|[^\s;@*`\'"]+)';

    /**
     * Matches the DEFINER clause of a CREATE or ALTER statement, with
     * everything before it in group 1.
     *
     * It is anchored to the start of the statement, and only the syntax MySQL
     * allows before the clause may come first. That keeps "DEFINER=" inside
     * row data or a routine body untouched. The end marker of
     * mysqldump's versioned comment is not part of the match.
     */
    private const DEFINER_PATTERN = '~^(\s*(?:/\*!\d*\s*)?(?:CREATE|ALTER)\b'
        . '(?:\s+|\*/|/\*!\d*|OR\s+REPLACE\b|ALGORITHM\s*=\s*\w+)*)'
        . 'DEFINER\s*=\s*' . self::NAME . '(?:\s*@\s*' . self::NAME . ')?~i';

    /**
     * Remove the `DEFINER=...` clause from a DDL statement. Statements without
     * one are returned unchanged.
     */
    public function stripDefiner(string $statement): string
    {
        // preg_replace returns null only on regex engine failure (PCRE limits).
        return preg_replace(self::DEFINER_PATTERN, '$1', $statement) ?? $statement;
    }
}
