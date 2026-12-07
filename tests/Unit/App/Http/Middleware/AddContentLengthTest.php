<?php

namespace Ushahidi\Tests\Unit\App\Http\Middleware;

use App\Http\Middleware\AddContentLength;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Ushahidi\Tests\TestCase;

class AddContentLengthTest extends TestCase
{
    private function pass($response)
    {
        return (new AddContentLength())->handle(Request::create('/'), function () use ($response) {
            return $response;
        });
    }

    public function testSetsTheByteLengthOfAnOrdinaryResponse()
    {
        $this->assertSame('6', (string) $this->pass(new Response('héllo'))->headers->get('Content-Length'));
    }

    public function testLeavesStreamedDownloadsAlone()
    {
        $response = $this->pass(new StreamedResponse(function () {
            echo 'a,b';
        }));

        $this->assertNull($response->headers->get('Content-Length'));
    }
}
