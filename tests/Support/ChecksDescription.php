<?php

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Osteel\OpenApi\Testing\ValidatorBuilder;
use Osteel\OpenApi\Testing\ValidatorInterface;

/** Checks real requests and answers against the API descriptions in docs/. */
trait ChecksDescription
{
    /** @var array<string, ValidatorInterface> */
    private static array $descriptions = [];

    protected function assertDescribed(TestResponse $answer, string $method, string $path): void
    {
        $this->assertTrue($this->description($path)->validate($answer->baseResponse, $path, $method));
    }

    /** The request the test just sent. Only for ones that should be accepted. */
    protected function assertRequestDescribed(string $method, string $path): void
    {
        $this->assertTrue($this->description($path)->validate(app(Request::class), $path, $method));
    }

    private function description(string $path): ValidatorInterface
    {
        $file = str_starts_with($path, '/api/computer/') ? 'computer-api.yaml' : 'openapi.yaml';

        return self::$descriptions[$file] ??= ValidatorBuilder::fromYamlFile(base_path('docs/'.$file))->getValidator();
    }
}
