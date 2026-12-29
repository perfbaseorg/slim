<?php

namespace Perfbase\Slim\Tests;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;
use Throwable;

class FakeHttpClient implements HttpClientInterface
{
    /** @var array<int, SubmitResult|Throwable> Answers in order; success once used up. */
    public array $answers = [];

    /** @var array<int, array{calls: array<int, string>, attributes: array<string, string>}> */
    public array $uploads = [];

    /**
     * @param array<string, mixed> $options
     */
    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->uploads[] = json_decode($options['body'], true);
        $answer = array_shift($this->answers) ?? SubmitResult::success(202);

        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
