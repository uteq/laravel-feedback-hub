<?php

declare(strict_types=1);

namespace Uteq\FeedbackHub\Http\Controllers;

use Illuminate\Validation\ValidationException;

/**
 * An app may render JSON errors for its own API only (shouldRenderJsonWhen). The widget would then get a redirect for
 * invalid input, which it cannot tell from being signed out.
 */
trait AnswersInvalidInputWithJson
{
    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     */
    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (ValidationException $exception) {
            return $exception->response ?? response()->json(['message' => $exception->getMessage(), 'errors' => $exception->errors()], $exception->status);
        }
    }
}
