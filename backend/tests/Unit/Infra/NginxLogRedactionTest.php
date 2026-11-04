<?php

namespace Tests\Unit\Infra;

use PHPUnit\Framework\TestCase;

/** The access log must not carry the Meta verify token or email signatures (checked against the real nginx image by hand). */
class NginxLogRedactionTest extends TestCase
{
    public function test_the_access_log_hides_queries_that_carry_secrets(): void
    {
        $conf = (string) file_get_contents(__DIR__.'/../../../docker/nginx.conf');

        $this->assertStringContainsString('map $request_uri $loggable_uri', $conf);
        $this->assertStringContainsString('(token|signature|secret|password|code=)', $conf);
        $this->assertStringContainsString('access_log /dev/stdout redacted;', $conf);
        $this->assertStringNotContainsString('access_log /dev/stdout;', $conf);
    }
}
