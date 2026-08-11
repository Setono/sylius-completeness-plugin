<?php

declare(strict_types=1);

namespace Setono\SyliusCompletenessPlugin\Tests\Expression;

use PHPUnit\Framework\TestCase;
use Setono\SyliusCompletenessPlugin\Expression\LintResult;
use Symfony\Component\ExpressionLanguage\SyntaxError;

final class LintResultTest extends TestCase
{
    /**
     * @test
     */
    public function it_creates_a_valid_result(): void
    {
        $result = LintResult::valid();

        self::assertTrue($result->valid);
        self::assertNull($result->error);
        self::assertNull($result->position);
        self::assertSame(['valid' => true, 'error' => null, 'position' => null], $result->jsonSerialize());
    }

    /**
     * @test
     */
    public function it_extracts_the_position_and_drops_the_expression_tail_from_a_syntax_error(): void
    {
        $result = LintResult::fromSyntaxError(new SyntaxError('Unexpected token "operator" of value "*"', 5, 'foo * *'));

        self::assertFalse($result->valid);
        self::assertSame('Unexpected token "operator" of value "*" around position 5.', $result->error);
        self::assertSame(5, $result->position);
    }

    /**
     * @test
     */
    public function it_keeps_a_did_you_mean_proposal(): void
    {
        $result = LintResult::fromSyntaxError(
            new SyntaxError('The function "wordcount" does not exist', 1, 'wordcount(product)', 'wordcount', ['word_count']),
        );

        self::assertFalse($result->valid);
        self::assertSame('The function "wordcount" does not exist around position 1. Did you mean "word_count"?', $result->error);
        self::assertSame(1, $result->position);
    }

    /**
     * @test
     */
    public function it_drops_the_tail_of_a_multiline_expression(): void
    {
        $result = LintResult::fromSyntaxError(new SyntaxError('Unclosed "("', 4, "foo(\n1"));

        self::assertFalse($result->valid);
        self::assertSame('Unclosed "(" around position 4.', $result->error);
        self::assertSame(4, $result->position);
    }

    /**
     * @test
     */
    public function it_serializes_an_invalid_result(): void
    {
        $result = LintResult::fromSyntaxError(new SyntaxError('Unexpected character "#"', 3, 'a #'));

        self::assertSame(
            ['valid' => false, 'error' => 'Unexpected character "#" around position 3.', 'position' => 3],
            $result->jsonSerialize(),
        );
    }
}
