<?php

declare(strict_types=1);

namespace Setono\SyliusCompletenessPlugin\Expression;

use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * The JSON payload of the admin lint endpoint: whether an expression compiles and, when it does not,
 * the error message and the approximate character position the editor should mark
 */
final class LintResult implements \JsonSerializable
{
    private function __construct(
        public readonly bool $valid,
        public readonly ?string $error = null,
        public readonly ?int $position = null,
    ) {
    }

    public static function valid(): self
    {
        return new self(true);
    }

    public static function fromSyntaxError(SyntaxError $syntaxError): self
    {
        $message = $syntaxError->getMessage();

        // the raw message repeats the whole expression ('… around position 5 for expression `…`.
        // Did you mean "…"?'); the editor shows the message next to the expression itself, so that
        // part is dropped while the period and a possible did-you-mean proposal are kept
        $message = (string) preg_replace('/ for expression `.*`(?=\.(?: Did you mean "[^"]+"\?)?$)/s', '', $message);

        $position = null;
        if (1 === preg_match('/around position (\d+)/', $message, $matches)) {
            $position = (int) $matches[1];
        }

        return new self(false, $message, $position);
    }

    /**
     * @return array{valid: bool, error: string|null, position: int|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'valid' => $this->valid,
            'error' => $this->error,
            'position' => $this->position,
        ];
    }
}
