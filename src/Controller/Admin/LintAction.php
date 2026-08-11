<?php

declare(strict_types=1);

namespace Setono\SyliusCompletenessPlugin\Controller\Admin;

use Setono\SyliusCompletenessPlugin\Exception\InvalidExpressionException;
use Setono\SyliusCompletenessPlugin\Expression\ExpressionValidatorInterface;
use Setono\SyliusCompletenessPlugin\Expression\LintResult;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lints a condition/expression for the as-you-type feedback in the expression editor. It runs the same
 * validator that guards rule saves, so the live feedback can never disagree with what a save accepts
 */
final class LintAction
{
    public function __construct(private readonly ExpressionValidatorInterface $expressionValidator)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $expression = $request->request->get('expression');
        $expression = is_scalar($expression) ? (string) $expression : '';

        // both slots are optional, so an empty expression is trivially valid
        if ('' === trim($expression)) {
            return new JsonResponse(LintResult::valid());
        }

        try {
            $this->expressionValidator->validate($expression);
        } catch (InvalidExpressionException $e) {
            $syntaxError = $e->getPrevious();
            if (!$syntaxError instanceof SyntaxError) {
                throw $e;
            }

            return new JsonResponse(LintResult::fromSyntaxError($syntaxError));
        }

        return new JsonResponse(LintResult::valid());
    }
}
