<?php

namespace App\Console\Commands;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Aws\Sts\StsClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Local development only. Proves the PHP runtime (not just the AWS CLI) can reach Bedrock
 * Sonnet with the configured profile, and says which identity and model were used. Prints no
 * credentials and no account number.
 */
class LocalBedrockCheckCommand extends Command
{
    protected $signature = 'local:bedrock-check';

    protected $description = 'Local only: verify AWS identity and one real Bedrock call on the configured Kernel model from this PHP runtime';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Refusing to run: APP_ENV must be "local".');

            return self::FAILURE;
        }

        $profile = (string) (getenv('AWS_PROFILE') ?: '(default chain)');
        $region = (string) config('ai.bedrock.region', env('BEDROCK_REGION', 'ap-south-1'));
        $this->line("AWS profile: {$profile} | region: {$region}");

        try {
            $arn = (new StsClient(['region' => $region, 'version' => 'latest']))->getCallerIdentity()['Arn'];
        } catch (Throwable $e) {
            $this->error('AWS identity check failed: '.class_basename($e).' - '.mb_substr(preg_replace('/\d{12}/', '<acct>', $e->getMessage()), 0, 160));
            $this->line('If the session expired, run: aws login --profile '.$profile);

            return self::FAILURE;
        }
        $identity = preg_replace('/\d{12}/', '<acct>', $arn);
        $this->line("Caller identity: {$identity}");
        if (str_ends_with($identity, ':root')) {
            $this->error('This is the ROOT user. Use the dedicated non-root profile instead.');

            return self::FAILURE;
        }

        $business = Business::where('slug', 'local-dev-karachi-grill')->first();
        if ($business === null) {
            $this->error('Run php artisan local:whatsapp-test-tenant first (metering needs a tenant).');

            return self::FAILURE;
        }

        $model = (string) config('agent.kernel.model');
        $context = new AiProviderCallContext((string) $business->id, null, null, BusinessAiSetting::PROVIDER_MODE_MANAGED, null, null, $model, null, 'text');
        try {
            $reply = app(AiLlmClient::class)->generateContent([AiMessage::user('Reply with exactly: BEDROCK_OK')], [], 'You are a connectivity probe.', $context);
        } catch (Throwable $e) {
            $this->error('Bedrock call failed: '.class_basename($e).' - '.mb_substr(preg_replace('/\d{12}/', '<acct>', $e->getMessage()), 0, 200));

            return self::FAILURE;
        }

        $call = $business->aiProviderCalls()->latest('created_at')->first();
        $this->line('Requested model: '.$model);
        $this->line('Recorded provider/model: '.($call?->provider ?? '?').' / '.($call?->requested_model ?? '?'));
        $this->line('Reply: '.trim((string) $reply->text));

        // The call must be recorded as Bedrock on the model that was asked for (the Kernel model is configurable).
        return $call?->provider === 'bedrock' && (string) $call->requested_model === $model ? self::SUCCESS : self::FAILURE;
    }
}
