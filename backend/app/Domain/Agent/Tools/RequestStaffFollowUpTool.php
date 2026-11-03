<?php

namespace App\Domain\Agent\Tools;

/**
 * Records that a person should follow up. The host applies the signal after the
 * turn by flagging the conversation for attention; AI handling is not switched off.
 */
class RequestStaffFollowUpTool implements AgentTool
{
    public const SIGNAL = 'staff_follow_up';

    public function name(): string
    {
        return 'request_staff_follow_up';
    }

    public function description(): string
    {
        return 'Ask a team member to follow up with this customer. Use when the customer asks for a person, or needs information or an action you cannot provide.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'reason' => ['type' => 'STRING', 'description' => 'One short sentence for the team.', 'minLength' => 3, 'maxLength' => 300],
            ],
            'required' => ['reason'],
        ];
    }

    public function tier(): ToolTier
    {
        return ToolTier::Signal;
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        return ToolResult::ok(['recorded' => true], [self::SIGNAL => trim((string) $arguments['reason'])]);
    }
}
