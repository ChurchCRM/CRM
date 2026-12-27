<?php

namespace ChurchCRM\Backup;

/**
 * Reads the names and keywords of a dump, without its values and comments, for what a
 * restore cannot undo or check:
 * - a statement that drops this database, or creates or uses another one;
 * - a stored procedure, function or event, which the record of the live schema does not keep;
 * - SQL run from a string (PREPARE, EXECUTE IMMEDIATE) or from a routine (CALL);
 * - a DELIMITER set to a quote, which the importer reads as a delimiter and this scan as a value;
 * - a name starting with crmrb_, which would rewrite that record.
 *
 * SqlDumpCompleteness feeds it the code between quoted values and comments; names in
 * backticks or double quotes arrive whole.
 */
final class SqlDumpStatements
{
    private const int FLUSH_BYTES = 65536;
    private const int NAME_BYTES = 1024;
    private const string TOKEN = '/`([^`]*)`|([A-Za-z0-9_$\x80-\xFF]+)|\S/';
    // Words that can stand between CREATE, ALTER or DROP and the kind of object.
    private const int DDL_TOKENS = 24;
    private const array ROUTINES = ['PROCEDURE', 'FUNCTION', 'EVENT', 'PACKAGE'];
    private const array OBJECTS = ['TABLE', 'VIEW', 'TRIGGER', 'INDEX', 'UNIQUE', 'FULLTEXT', 'SPATIAL', 'TEMPORARY', 'USER', 'ROLE', 'SERVER', 'SEQUENCE', 'TABLESPACE', 'DATABASE', 'SCHEMA', ...self::ROUTINES];

    private string $code = '';
    private string $name = '';
    private string $expect = '';
    private string $verb = '';
    private int $ddlTokens = 0;
    private bool $orReplace = false;
    private bool $reserved = false;
    private bool $versionNumber = false;
    /** @var array{0: string, 1: string, 2: string}|null kind, statement, database the dump names */
    private ?array $refused = null;

    public function __construct(private readonly string $database)
    {
    }

    public function code(string $text): void
    {
        if ($this->versionNumber && $text !== '') {
            // The server reads the digits after /*! or /*M! as a version, not as part of a word: /*!50000DROP runs DROP.
            $text = ltrim($text, '0123456789');
            $this->versionNumber = $text === '';
        }
        $this->code .= $text;
        if (strlen($this->code) > self::FLUSH_BYTES) {
            $this->flush(false);
        }
    }

    public function gap(): void
    {
        $this->versionNumber = false;
        $this->code .= ' ';
    }

    public function versionComment(): void
    {
        $this->gap();
        $this->versionNumber = true;
    }

    public function value(): void
    {
        $this->code .= " ' ";
    }

    public function name(string $piece): void
    {
        if (strlen($this->name) < self::NAME_BYTES) {
            $this->name .= $piece;
        }
    }

    public function endName(): void
    {
        $this->code .= '`' . str_replace('`', '', $this->name) . '`';
        $this->name = '';
    }

    /**
     * @throws RestoreReservedNameException when the dump names a crmrb_ object
     * @throws RestoreDatabaseStatementException when the dump drops a database or leaves this one
     */
    public function assertSafe(string $path): void
    {
        $this->flush(true);
        if ($this->reserved) {
            throw new RestoreReservedNameException('The dump names crmrb_ objects: ' . $path);
        }
        if ($this->refused !== null) {
            [$kind, $statement, $named] = $this->refused;

            throw new RestoreDatabaseStatementException('The dump runs ' . $statement . ': ' . $path, $kind, $named, $this->database);
        }
    }

    private function flush(bool $atEnd): void
    {
        preg_match_all(self::TOKEN, $this->code, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $keep = '';
        $last = end($tokens);
        if (!$atEnd && $last !== false && $last[0][1] + strlen($last[0][0]) === strlen($this->code)) {
            // A word cut by the read may go on in the next piece of code.
            $keep = $last[0][0];
            array_pop($tokens);
        }
        foreach ($tokens as $token) {
            if (isset($token[1]) && $token[1][1] >= 0) {
                $this->token('name', $token[1][0]);
            } elseif (isset($token[2]) && $token[2][1] >= 0) {
                $this->token('word', $token[2][0]);
            } else {
                $this->token('other', $token[0][0]);
            }
        }
        $this->code = $keep;
    }

    private function token(string $kind, string $text): void
    {
        if ($kind !== 'other' && stripos($text, LiveSchemaSetAside::PREFIX) === 0) {
            $this->reserved = true;
        }
        $word = $kind === 'word' ? strtoupper($text) : null;
        $expect = $this->expect;
        $this->expect = '';
        switch ($expect) {
            case 'object':
                if ($text === ';' || ++$this->ddlTokens > self::DDL_TOKENS) {
                    break;
                }
                if (!in_array($word, self::OBJECTS, true)) {
                    $this->orReplace = $this->orReplace || $word === 'REPLACE';
                    $this->expect = 'object';

                    return;
                }
                if (in_array($word, self::ROUTINES, true)) {
                    $this->refuse(RestoreDatabaseStatementException::ROUTINES, $this->verb . ' ' . $word);
                } elseif ($word === 'DATABASE' || $word === 'SCHEMA') {
                    if ($this->verb === 'DROP') {
                        $this->refuse(RestoreDatabaseStatementException::REPLACES_DATABASE, 'DROP ' . $word);
                    } elseif ($this->verb === 'CREATE' && $this->orReplace) {
                        $this->refuse(RestoreDatabaseStatementException::REPLACES_DATABASE, 'CREATE OR REPLACE ' . $word);
                    } elseif ($this->verb === 'CREATE') {
                        $this->expect = 'database';
                    }
                }

                return;
            case 'database':
                if (in_array($word, ['IF', 'NOT', 'EXISTS'], true)) {
                    $this->expect = 'database';

                    return;
                }
                if ($kind !== 'other' && $text !== $this->database) {
                    $this->refuse(RestoreDatabaseStatementException::OTHER_DATABASE, 'CREATE DATABASE ' . $text, $text);
                }

                return;
            case 'use':
                if ($kind !== 'other' && !in_array($word, ['INDEX', 'KEY'], true)) {
                    if ($text !== $this->database) {
                        $this->refuse(RestoreDatabaseStatementException::OTHER_DATABASE, 'USE ' . $text, $text);
                    }

                    return;
                }
                break;
            case 'PREPARE':
            case 'CALL':
                if ($kind !== 'other') {
                    $this->refuse(RestoreDatabaseStatementException::DYNAMIC_SQL, $expect);

                    return;
                }
                break;
            case 'DELIMITER':
                if ($kind === 'name' || $text === "'") {
                    $this->refuse(RestoreDatabaseStatementException::DYNAMIC_SQL, 'DELIMITER set to a quote');

                    return;
                }
                break;
            case 'EXECUTE':
                if ($word === 'IMMEDIATE') {
                    $this->refuse(RestoreDatabaseStatementException::DYNAMIC_SQL, 'EXECUTE IMMEDIATE');

                    return;
                }
                break;
        }
        if (in_array($word, ['CREATE', 'ALTER', 'DROP'], true)) {
            $this->verb = $word;
            $this->ddlTokens = 0;
            $this->orReplace = false;
            $this->expect = 'object';
        } elseif ($word === 'USE') {
            $this->expect = 'use';
        } elseif (in_array($word, ['PREPARE', 'EXECUTE', 'CALL', 'DELIMITER'], true)) {
            $this->expect = $word;
        }
    }

    private function refuse(string $kind, string $statement, string $database = ''): void
    {
        $this->refused ??= [$kind, $statement, mb_substr($database, 0, 64)];
    }
}
