<?php

namespace Tests\Unit;

use App\Integrations\Mail\GraphErrorMessage;
use PHPUnit\Framework\TestCase;

class GraphErrorMessageTest extends TestCase
{
    private const PERMISSIONS = "Access to this API requires the following permissions: 'Mail.Send,Mail.Send.All,Mail.Send.Shared'. However, the application only has the following permissions granted: ''.";

    private function graph403(): string
    {
        return 'Unable to send an email: '.json_encode(['error' => [
            'code' => 'ErrorAccessDenied',
            'message' => 'Access is denied. Check credentials and try again.',
            'innererror' => [
                'message' => 'Access is denied. Check credentials and try again.',
                'type' => 'Microsoft.Exchange.Services.OData.ODataAuthorizationException',
                'internalexception' => [
                    'message' => self::PERMISSIONS,
                    'type' => 'Microsoft.Exchange.Services.OData.ODataAuthorizationException',
                ],
            ],
        ]]).' (code 403).';
    }

    public function test_uses_the_code_and_the_innermost_message(): void
    {
        $this->assertSame('ErrorAccessDenied: '.self::PERMISSIONS, GraphErrorMessage::readable($this->graph403()));
    }

    public function test_reads_a_truncated_error(): void
    {
        $truncated = mb_substr($this->graph403(), 0, 500);

        $this->assertSame('ErrorAccessDenied: '.self::PERMISSIONS, GraphErrorMessage::readable($truncated));
    }

    public function test_reads_a_top_level_message(): void
    {
        $raw = 'Unable to send an email: {"error":{"code":"ErrorInvalidRecipients","message":"At least one recipient isn\'t valid."}} (code 400).';

        $this->assertSame("ErrorInvalidRecipients: At least one recipient isn't valid.", GraphErrorMessage::readable($raw));
    }

    public function test_reads_a_sign_in_error_without_trace_lines(): void
    {
        $raw = 'Unable to authenticate: '.json_encode([
            'error' => 'invalid_client',
            'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: abc\r\nCorrelation ID: def",
            'error_codes' => [7000215],
        ]).' (code 401).';

        $this->assertSame('invalid_client: AADSTS7000215: Invalid client secret provided.', GraphErrorMessage::readable($raw));
    }

    public function test_leaves_plain_messages_alone(): void
    {
        $this->assertSame('Could not reach the remote Microsoft server.', GraphErrorMessage::readable('Could not reach the remote Microsoft server.'));
    }

    public function test_is_idempotent(): void
    {
        $once = GraphErrorMessage::readable($this->graph403());

        $this->assertSame($once, GraphErrorMessage::readable($once));
    }
}
