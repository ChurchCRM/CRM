<?php

namespace ChurchCRM\Backup;

/**
 * Reads the names and keywords of a dump, without its values and comments, for the two
 * things a restore cannot undo: a statement that drops or leaves this database, and a
 * crmrb_ name that would rewrite the record of the live schema.
 *
 * SqlDumpCompleteness feeds it the code between quoted values and comments; names in
 * backticks or double quotes arrive whole.
 */
final class SqlDumpStatements
{
    private const int FLUSH_BYTES = 65536;
    private const int NAME_BYTES = 1024;
    private const string TOKEN = '/`([^`]*)`|([A-Za-z0-9_$\x80-\xFF]+)|\S/';

    private string $code = '';
    private string $name = '';
    private string $expect = '';
    private bool $reserved = false;
    private ?string $refused = null;

    public function __construct(private readonly string $database)
    {
    }

    public function code(string $text): void
    {
        $this->code .= $text;
        if (strlen($this->code) > self::FLUSH_BYTES) {
            $this->flush(false);
        }
    }

    public function gap(): void
    {
        $this->code .= ' ';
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
            throw new RestoreDatabaseStatementException('The dump runs ' . $this->refused . ': ' . $path);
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
        if ($kind !== 'other' && stripos($text, LiveSchemaSetAside::PREFIX) !== false) {
            $this->reserved = true;
        }
        // A version number opens each version comment.
        if ($kind === 'word' && ctype_digit($text)) {
            return;
        }
        $word = $kind === 'word' ? strtoupper($text) : null;
        $expect = $this->expect;
        $this->expect = '';
        switch ($expect) {
            case 'drop':
                if ($word === 'DATABASE' || $word === 'SCHEMA') {
                    $this->refuse('DROP ' . $word);

                    return;
                }
                break;
            case 'create':
                if ($word === 'DATABASE' || $word === 'SCHEMA') {
                    $this->expect = 'database';

                    return;
                }
                break;
            case 'database':
                if (in_array($word, ['IF', 'NOT', 'EXISTS'], true)) {
                    $this->expect = 'database';

                    return;
                }
                if ($kind !== 'other' && $text !== $this->database) {
                    $this->refuse('CREATE DATABASE ' . $text);
                }

                return;
            case 'use':
                if ($kind !== 'other' && !in_array($word, ['INDEX', 'KEY'], true)) {
                    if ($text !== $this->database) {
                        $this->refuse('USE ' . $text);
                    }

                    return;
                }
                break;
        }
        $this->expect = match ($word) {
            'DROP' => 'drop',
            'CREATE' => 'create',
            'USE' => 'use',
            default => '',
        };
    }

    private function refuse(string $statement): void
    {
        $this->refused ??= $statement;
    }
}
