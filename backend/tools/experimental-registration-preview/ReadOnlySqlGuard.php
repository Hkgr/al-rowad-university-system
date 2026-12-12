<?php

namespace AlRowad\Operator\ExperimentalRegistrationPreview;

/** Fixed-purpose preview guard, shared verbatim by the private launcher and its tests. */
final class ReadOnlySqlGuard
{
    public const CONTRACT = 'experimental-registration-preview.read-guard.v1';

    private array $rejections = [];

    public function assertRead(string $sql): void
    {
        $clean = $this->code($sql);
        $rule = null;
        if ($clean === null) {
            $rule = 'unsupported_quoting';
        } elseif (! preg_match('/^\s*(SELECT|SHOW|WITH)\b/i', $clean)) {
            $rule = 'statement_not_read';
        } elseif (preg_match('/;|--|#|\/\*/', $clean)) {
            $rule = 'multiple_statements_or_comments';
        } else {
            // SHOW CREATE is introspection, never CREATE execution. Other CREATE tokens stay blocked.
            $clean = preg_replace('/^(\s*SHOW\s+)CREATE(?=\s+(TABLE|VIEW|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b)/i', '$1', $clean);
            if (preg_match('/\b(INSERT|UPDATE|DELETE|CALL|ALTER|DROP|CREATE|TRUNCATE|GRANT|REVOKE|SET|FOR|LOCK|INTO|GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|NEXTVAL)\b|\bREPLACE\b(?!\s*\()/i', $clean, $match)) {
                $rule = 'forbidden_token:'.strtoupper($match[0]);
            }
        }
        if ($rule !== null) {
            $failure = ['rule' => $rule, 'sql_sha256' => hash('sha256', $sql)];
            $this->rejections[] = $failure;
            throw new \RuntimeException('Read-only guard rejected SQL: '.$rule.'; sha256='.$failure['sql_sha256']);
        }
    }

    public function rejections(): array
    {
        return $this->rejections;
    }

    /** Keep tokens outside literals/quoted identifiers. Fail closed on ambiguous escape modes. */
    private function code(string $sql): ?string
    {
        $out = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $quote = $sql[$i];
            if (! in_array($quote, ["'", '"', '`'], true)) {
                $out .= $quote;

                continue;
            }
            $closed = false;
            for ($i++; $i < $length; $i++) {
                if ($sql[$i] === '\\') {
                    return null;
                }
                if ($sql[$i] !== $quote) {
                    continue;
                }
                if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                    $i++;

                    continue;
                }
                $closed = true;
                break;
            }
            if (! $closed) {
                return null;
            }
            $out .= ' quoted_value ';
        }

        return $out;
    }
}
