<?php

declare(strict_types=1);

// Run standalone: php _devextras/test-chat-usage.php. No Synaplan install or provider key.
namespace Symfony\Bundle\FrameworkBundle\Controller;

class AbstractController {}

namespace App\Entity;

class User
{
    public function getId(): int { return 7; }
}

namespace App\AI\Service;

class AiFacade
{
    public array $response;
    public int $calls = 0;

    public function chat(array $messages, int $userId, array $options): array
    {
        ++$this->calls;

        return $this->response;
    }
}

namespace App\Service;

use App\AI\Service\AiFacade;
use App\Entity\User;
use Plugin\SynaAds\Controller\SynaAdsController;

class ModelConfigService
{
    public function getDefaultModel(string $type, int $userId): int { return 42; }
    public function getProviderForModel(int $id): string { return 'test'; }
    public function getModelName(int $id): string { return 'test-model'; }
}

class RateLimitService
{
    public array $rows = [];

    public function checkLimit(User $user, string $action): array { return ['allowed' => true]; }

    public function recordUsage(User $user, string $action, array $metadata): void
    {
        $this->rows[] = [$action, $metadata];
    }
}

require __DIR__.'/../synaads-plugin/backend/Controller/SynaAdsController.php';

$type = new \ReflectionClass(SynaAdsController::class);
$controller = $type->newInstanceWithoutConstructor();
$type->getProperty('aiFacade')->setValue($controller, $ai = new AiFacade());
$type->getProperty('modelConfigService')->setValue($controller, new ModelConfigService());
$type->getProperty('rateLimitService')->setValue($controller, $limits = new RateLimitService());

$usage = ['prompt_tokens' => 17, 'completion_tokens' => 5, 'cached_tokens' => 8];
foreach ([['facade_metered' => true, 'usage' => $usage], ['usage' => $usage], []] as $case) {
    $ai->response = $case + ['content' => 'reply'];
    $limits->rows = [];
    $ai->calls = 0;
    $response = $type->getMethod('callChat')->invoke($controller, new User(), [
        ['role' => 'user', 'content' => 'こんにちは'],
    ], 0.3, 100);

    if ($response !== $ai->response || 1 !== $ai->calls || 1 !== count($limits->rows)) {
        throw new \RuntimeException('Expected one request, its unchanged response and one quota row.');
    }
    [$action, $row] = $limits->rows[0];
    if ('MESSAGES' !== $action || 'SYNAADS' !== $row['source']) {
        throw new \RuntimeException('Lost the message allowance or source.');
    }
    if ($case['facade_metered'] ?? false) {
        if (true !== ($row['facade_metered'] ?? false) || !empty($row['usage']) || !empty($row['model_id'])
            || !empty($row['input_text']) || !empty($row['response_text'])) {
            throw new \RuntimeException('The quota row could meter the same chat twice.');
        }
    } elseif (($case['usage'] ?? []) !== $row['usage'] || 42 !== $row['model_id']
        || 'user: こんにちは' !== $row['input_text'] || 'reply' !== $row['response_text']) {
        throw new \RuntimeException('Missing provider usage or the byte-estimation fallback.');
    }
}
echo "Chat usage checks passed.\n";
