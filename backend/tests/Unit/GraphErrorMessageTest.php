<?php

namespace Tests\Unit\GraphErrorMessageTest;

use App\Integrations\Mail\GraphErrorMessage;

const PERMISSIONS = "Access to this API requires the following permissions: 'Mail.Send,Mail.Send.All,Mail.Send.Shared'. However, the application only has the following permissions granted: ''.";

function graph403(): string
{
    return 'Unable to send an email: '.json_encode(['error' => [
        'code' => 'ErrorAccessDenied',
        'message' => 'Access is denied. Check credentials and try again.',
        'innererror' => [
            'message' => 'Access is denied. Check credentials and try again.',
            'type' => 'Microsoft.Exchange.Services.OData.ODataAuthorizationException',
            'internalexception' => [
                'message' => PERMISSIONS,
                'type' => 'Microsoft.Exchange.Services.OData.ODataAuthorizationException',
            ],
        ],
    ]]).' (code 403).';
}

it('uses the code and the innermost message', function () {
    expect(GraphErrorMessage::readable(graph403()))->toBe('ErrorAccessDenied: '.PERMISSIONS);
});

it('reads a truncated error', function () {
    $truncated = mb_substr(graph403(), 0, 500);

    expect(GraphErrorMessage::readable($truncated))->toBe('ErrorAccessDenied: '.PERMISSIONS);
});

it('reads a top-level message', function () {
    $raw = 'Unable to send an email: {"error":{"code":"ErrorInvalidRecipients","message":"At least one recipient isn\'t valid."}} (code 400).';

    expect(GraphErrorMessage::readable($raw))->toBe("ErrorInvalidRecipients: At least one recipient isn't valid.");
});

it('reads a sign-in error without trace lines', function () {
    $raw = 'Unable to authenticate: '.json_encode([
        'error' => 'invalid_client',
        'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: abc\r\nCorrelation ID: def",
        'error_codes' => [7000215],
    ]).' (code 401).';

    expect(GraphErrorMessage::readable($raw))->toBe('invalid_client: AADSTS7000215: Invalid client secret provided.');
});

it('leaves plain messages alone', function () {
    expect(GraphErrorMessage::readable('Could not reach the remote Microsoft server.'))
        ->toBe('Could not reach the remote Microsoft server.');
});

it('is idempotent', function () {
    $once = GraphErrorMessage::readable(graph403());

    expect(GraphErrorMessage::readable($once))->toBe($once);
});
