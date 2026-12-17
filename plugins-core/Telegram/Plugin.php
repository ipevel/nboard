<?php

namespace Plugin\Telegram;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\PlanSwitchLogger;
use App\Services\ServerService;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\HookManager;
use App\Services\TelegramService;
use App\Services\TicketService;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Plugin extends AbstractPlugin
{
  protected array $commands = [];
  protected TelegramService $telegramService;

  protected array $commandConfigs = [
    '/start' => ['description' => '开始使用', 'handler' => 'handleStartCommand'],
    '/bind' => ['description' => '绑定账号', 'handler' => 'handleBindCommand'],
    '/traffic' => ['description' => '查看流量', 'handler' => 'handleTrafficCommand'],
    '/getlatesturl' => ['description' => '获取订阅链接', 'handler' => 'handleGetLatestUrlCommand'],
    '/switch' => ['description' => '切换同价套餐', 'handler' => 'handleSwitchPlanCommand'],
    '/nodes' => ['description' => '节点显示管理', 'handler' => 'handleNodesCommand'],
    '/hide' => ['description' => '隐藏节点', 'handler' => 'handleHideNodeCommand'],
    '/show' => ['description' => '显示节点', 'handler' => 'handleShowNodeCommand'],
    '/unbind' => ['description' => '解绑账号', 'handler' => 'handleUnbindCommand'],
  ];

  public function boot(): void
  {
    $this->telegramService = new TelegramService();
    $this->registerDefaultCommands();

    $this->filter('telegram.message.handle', [$this, 'handleMessage'], 10);
    $this->listen('telegram.message.unhandled', [$this, 'handleUnknownCommand'], 10);
    $this->listen('telegram.message.error', [$this, 'handleError'], 10);
    $this->filter('telegram.bot.commands', [$this, 'addBotCommands'], 10);
    $this->listen('ticket.create.after', [$this, 'sendTicketNotify'], 10);
    $this->listen('ticket.reply.user.after', [$this, 'sendTicketNotify'], 10);
    $this->listen('payment.notify.success', [$this, 'sendPaymentNotify'], 10);
  }

  public function sendPaymentNotify(Order $order): void
  {
    if (!$this->getConfig('enable_payment_notify', true)) {
      return;
    }

    $payment = $order->payment;
    if (!$payment) {
      Log::warning('支付通知失败：订单关联的支付方式不存在', ['order_id' => $order->id]);
      return;
    }

    $message = sprintf(
      "💰成功收款%s元\n" .
      "———————————————\n" .
      "支付接口：%s\n" .
      "支付渠道：%s\n" .
      "本站订单：`%s`",
      $order->total_amount / 100,
      Helper::escapeMarkdown($payment->payment),
      Helper::escapeMarkdown($payment->name),
      $order->trade_no
    );
    $this->telegramService->sendMessageWithAdmin($message, true);
  }

  public function sendTicketNotify(Ticket $ticket): void
  {
    if (!$this->getConfig('enable_ticket_notify', true)) {
      return;
    }

    $message = $ticket->messages()->latest()->first();
    $user = User::find($ticket->user_id);
    if (!$user)
      return;
    $user->load('plan');
    $transfer_enable = $this->transferToGBString($user->transfer_enable);
    $remaining_traffic = $this->transferToGBString($user->transfer_enable - $user->u - $user->d);
    $u = $this->transferToGBString($user->u);
    $d = $this->transferToGBString($user->d);
    $expired_at = $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '长期有效';
    $money = $user->balance / 100;
    $affmoney = $user->commission_balance / 100;
    $plan = $user->plan;
    $ip = request()?->ip() ?? '';
    $region = $ip ? (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? (new \Ip2Region())->simple($ip) : 'NULL') : '';
    $TGmessage = "📮 *工单提醒* #{$ticket->id}\n";
    $TGmessage .= "━━━━━━━━━━━━━━━━━━━━\n";
    $TGmessage .= "📧 邮箱: `{$user->email}`\n";
    $TGmessage .= "📍 位置: `{$region}`\n";

    if ($plan) {
      $TGmessage .= "📦 套餐: `" . Helper::escapeMarkdown($plan->name) . "`\n";
      $TGmessage .= "📊 流量: `{$remaining_traffic}G / {$transfer_enable}G` (剩余/总计)\n";
      $TGmessage .= "⬆️⬇️ 已用: `{$u}G / {$d}G`\n";
      $TGmessage .= "⏰ 到期: `{$expired_at}`\n";
    } else {
      $TGmessage .= "📦 套餐: `未订购任何套餐`\n";
    }

    $TGmessage .= "💰 余额: `{$money}元`\n";
    $TGmessage .= "💸 佣金: `{$affmoney}元`\n";
    $TGmessage .= "━━━━━━━━━━━━━━━━━━━━\n";
    $TGmessage .= "📝 *主题*: `" . Helper::escapeMarkdown($ticket->subject) . "`\n";
    $TGmessage .= "💬 *内容*: `" . Helper::escapeMarkdown($message->message) . "`";
    $this->telegramService->sendMessageWithAdmin($TGmessage, true);
  }

  protected function registerDefaultCommands(): void
  {
    foreach ($this->commandConfigs as $command => $config) {
      $this->registerTelegramCommand($command, [$this, $config['handler']]);
    }

    $this->registerReplyHandler('/(📮.*?工单提醒.*?#?|工单ID: ?)(\\d+)/', [$this, 'handleTicketReply']);
  }

  public function registerTelegramCommand(string $command, callable $handler): void
  {
    $this->commands['commands'][$command] = $handler;
  }

  public function registerReplyHandler(string $regex, callable $handler): void
  {
    $this->commands['replies'][$regex] = $handler;
  }

  /**
   * 发送消息给用户
   */
  protected function sendMessage(object $msg, string $message): void
  {
    $this->telegramService->sendMessage($msg->chat_id, $message, 'markdown');
  }

  /**
   * 检查是否为私聊
   */
  protected function checkPrivateChat(object $msg): bool
  {
    if (!$msg->is_private) {
      $this->sendMessage($msg, '请在私聊中使用此命令');
      return false;
    }
    return true;
  }

  /**
   * 获取绑定的用户
   */
  protected function getBoundUser(object $msg): ?User
  {
    $user = User::where('telegram_id', $msg->chat_id)->first();
    if (!$user) {
      $this->sendMessage($msg, '请先绑定账号');
      return null;
    }
    return $user;
  }

  public function handleStartCommand(object $msg): void
  {
    $welcomeTitle = $this->getConfig('start_welcome_title', '🎉 欢迎使用 NBoard Telegram Bot！');
    $botDescription = $this->getConfig('start_bot_description', '🤖 我是您的专属助手，可以帮助您：\\n• 绑定您的 NBoard 账号\\n• 查看流量使用情况\\n• 获取最新订阅链接\\n• 管理账号绑定状态');
    $footer = $this->getConfig('start_footer', '💡 提示：所有命令都需要在私聊中使用');

    $welcomeText = $welcomeTitle . "\n\n" . $botDescription . "\n\n";

    $user = User::where('telegram_id', $msg->chat_id)->first();
    if ($user) {
      $welcomeText .= "✅ 您已绑定账号：{$user->email}\n\n";
      $welcomeText .= $this->getConfig('start_unbind_guide', '📋 可用命令：\\n/traffic - 查看流量使用情况\\n/getlatesturl - 获取订阅链接\\n/unbind - 解绑账号');
    } else {
      $welcomeText .= $this->getConfig('start_bind_guide', '🔗 请先绑定您的 NBoard 账号：\\n1. 登录您的 NBoard 账户\\n2. 复制您的订阅链接\\n3. 发送 /bind + 订阅链接') . "\n\n";
      $welcomeText .= $this->getConfig('start_bind_commands', '📋 可用命令：\\n/bind [订阅链接] - 绑定账号');
    }

    $welcomeText .= "\n\n" . $footer;
    $welcomeText = str_replace('\\n', "\n", $welcomeText);

    $this->sendMessage($msg, $welcomeText);
  }

  public function handleMessage(bool $handled, array $data): bool
  {
    list($msg) = $data;
    if ($handled)
      return $handled;

    try {
      return match ($msg->message_type) {
        'message' => $this->handleCommandMessage($msg),
        'reply_message' => $this->handleReplyMessage($msg),
        'callback_query' => $this->handleCallbackQuery($msg),
        default => false
      };
    } catch (\Exception $e) {
      Log::error('Telegram 命令处理意外错误', [
        'command' => $msg->command ?? 'unknown',
        'chat_id' => $msg->chat_id ?? 'unknown',
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
      ]);

      if (isset($msg->chat_id)) {
        $this->telegramService->sendMessage($msg->chat_id, '系统繁忙，请稍后重试');
      }

      return true;
    }
  }

  protected function handleCommandMessage(object $msg): bool
  {
    if (!isset($this->commands['commands'][$msg->command])) {
      return false;
    }

    call_user_func($this->commands['commands'][$msg->command], $msg);
    return true;
  }

  protected function handleReplyMessage(object $msg): bool
  {
    if (!isset($this->commands['replies'])) {
      return false;
    }

    foreach ($this->commands['replies'] as $regex => $handler) {
      if (preg_match($regex, $msg->reply_text, $matches)) {
        call_user_func($handler, $msg, $matches);
        return true;
      }
    }

    return false;
  }

  public function handleUnknownCommand(array $data): void
  {
    list($msg) = $data;
    if (!$msg->is_private || $msg->message_type !== 'message')
      return;

    $helpText = $this->getConfig('help_text', '未知命令，请查看帮助');
    $this->telegramService->sendMessage($msg->chat_id, $helpText);
  }

  public function handleError(array $data): void
  {
    list($msg, $e) = $data;
    Log::error('Telegram 消息处理错误', [
      'chat_id' => $msg->chat_id ?? 'unknown',
      'command' => $msg->command ?? 'unknown',
      'message_type' => $msg->message_type ?? 'unknown',
      'error' => $e->getMessage(),
      'file' => $e->getFile(),
      'line' => $e->getLine()
    ]);
  }

  public function handleBindCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $subscribeUrl = $msg->args[0] ?? null;
    if (!$subscribeUrl) {
      $this->sendMessage($msg, '参数有误，请携带订阅地址发送');
      return;
    }

    $token = $this->extractTokenFromUrl($subscribeUrl);
    if (!$token) {
      $this->sendMessage($msg, '订阅地址无效');
      return;
    }

    $user = User::where('token', $token)->first();
    if (!$user) {
      $this->sendMessage($msg, '用户不存在');
      return;
    }

    if ($user->telegram_id) {
      $this->sendMessage($msg, '该账号已经绑定了Telegram账号');
      return;
    }

    $user->telegram_id = $msg->chat_id;
    if (!$user->save()) {
      $this->sendMessage($msg, '设置失败');
      return;
    }

    HookManager::call('user.telegram.bind.after', [$user]);
    $this->sendMessage($msg, '绑定成功');
  }

  protected function extractTokenFromUrl(string $url): ?string
  {
    $parsedUrl = parse_url($url);

    if (isset($parsedUrl['query'])) {
      parse_str($parsedUrl['query'], $query);
      if (isset($query['token'])) {
        return $query['token'];
      }
    }

    if (isset($parsedUrl['path'])) {
      $pathParts = explode('/', trim($parsedUrl['path'], '/'));
      $lastPart = end($pathParts);
      return $lastPart ?: null;
    }

    return null;
  }

  public function handleTrafficCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $transferUsed = $user->u + $user->d;
    $transferTotal = $user->transfer_enable;
    $transferRemaining = $transferTotal - $transferUsed;
    $usagePercentage = $transferTotal > 0 ? ($transferUsed / $transferTotal) * 100 : 0;

    $text = sprintf(
      "📊 流量使用情况\n\n已用流量：%sG\n总流量：%sG\n剩余流量：%sG\n使用率：%.2f%%",
      $this->transferToGBString($transferUsed),
      $this->transferToGBString($transferTotal),
      $this->transferToGBString($transferRemaining),
      $usagePercentage
    );

    $this->sendMessage($msg, $text);
  }

  public function handleGetLatestUrlCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $subscribeUrl = Helper::getSubscribeUrl($user->token);
    $text = sprintf("🔗 您的订阅链接：\n\n%s", $subscribeUrl);

    $this->sendMessage($msg, $text);
  }

  /**
   * 获取同价可切换套餐
   */
  protected function getSwitchCandidates(User $user): array
  {
    if (!$user->plan_id) {
      return [null, collect()];
    }
    $currentPlan = Plan::find($user->plan_id);
    if (!$currentPlan) {
      return [null, collect()];
    }

    $candidates = Plan::query()
      ->where('sell', 1)
      ->where('show', 1)
      ->where('id', '!=', $currentPlan->id)
      ->orderBy('sort')
      ->orderBy('id')
      ->get()
      ->filter(fn($plan) => $this->priceSignature($plan) === $this->priceSignature($currentPlan))
      ->values();

    return [$currentPlan, $candidates];
  }

  /**
   * 执行套餐切换（含冷却校验与审计），返回 [是否成功, 提示文案]
   */
  protected function performPlanSwitch(User $user, Plan $currentPlan, Plan $targetPlan, int $operatorId): array
  {
    $lastSwitchAt = (int) DB::table('v2_plan_switch_logs')
      ->where('user_id', $user->id)
      ->max('created_at');
    $cooldown = 7 * 86400;
    if ($lastSwitchAt > 0 && time() - $lastSwitchAt < $cooldown) {
      $nextTime = date('Y-m-d H:i', $lastSwitchAt + $cooldown);
      return [false, "每 7 天只能切换 1 次套餐，下次可切换时间：{$nextTime}"];
    }

    $logger = new PlanSwitchLogger();
    $before = $logger->snapshot($user);

    $switched = DB::transaction(function () use ($user, $currentPlan, $targetPlan, $logger, $before, $operatorId) {
      $user->plan_id = $targetPlan->id;
      $user->group_id = $targetPlan->group_id;

      if (!$user->save()) {
        return false;
      }

      $logger->record(
        $user,
        (int) $currentPlan->id,
        (int) $targetPlan->id,
        PlanSwitchLogger::SOURCE_TELEGRAM,
        $operatorId,
        $before,
        $logger->snapshot($user)
      );

      return true;
    });

    if (!$switched) {
      return [false, '切换失败，请稍后重试'];
    }

    return [true, "✅ 套餐已切换为：{$targetPlan->name}\n到期时间与已用流量保持不变，请更新订阅生效"];
  }

  /**
   * 套餐切换按钮键盘
   */
  protected function buildSwitchKeyboard($candidates): array
  {
    $rows = [];
    foreach ($candidates as $plan) {
      $rows[] = [[
        'text' => '切换 → ' . $plan->name,
        'callback_data' => 'sw:p:' . $plan->id,
      ]];
    }
    return $rows;
  }

  public function handleSwitchPlanCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    if (!$user->plan_id) {
      $this->sendMessage($msg, '您当前没有套餐，无法切换');
      return;
    }

    [$currentPlan, $candidates] = $this->getSwitchCandidates($user);
    if (!$currentPlan) {
      $this->sendMessage($msg, '当前套餐不存在，请联系管理员');
      return;
    }

    if ($candidates->isEmpty()) {
      $this->sendMessage($msg, '当前没有可切换的同价套餐');
      return;
    }

    $args = $msg->args ?? [];
    if (count($args) === 0) {
      $lines = ["📦 当前套餐：{$currentPlan->name}", '', '可切换的同价套餐：'];
      foreach ($candidates as $index => $plan) {
        $lines[] = ($index + 1) . '. ' . $plan->name;
      }
      $lines[] = '';
      $lines[] = '点击下方按钮切换，或发送 /switch 编号（每 7 天限 1 次）';

      $this->telegramService->sendMessageWithKeyboard(
        $msg->chat_id,
        implode("\n", $lines),
        $this->buildSwitchKeyboard($candidates),
        'markdown'
      );
      return;
    }

    $index = (int) $args[0];
    if ($index < 1 || $index > $candidates->count()) {
      $this->sendMessage($msg, '无效的编号，请发送 /switch 查看可切换套餐');
      return;
    }

    [$ok, $text] = $this->performPlanSwitch($user, $currentPlan, $candidates[$index - 1], (int) $msg->chat_id);
    $this->sendMessage($msg, $text);
  }

  /**
   * 生成套餐价格签名，仅比较非空价格项，用于判断是否同价
   */
  protected function priceSignature(Plan $plan): string
  {
    $prices = is_array($plan->prices) ? $plan->prices : [];
    $normalized = [];
    foreach ($prices as $period => $value) {
      if ($value === null || $value === '') {
        continue;
      }
      $normalized[$period] = (string) $value;
    }
    ksort($normalized);
    return json_encode($normalized);
  }

  /**
   * 获取用户全部可用节点及隐藏记录（不过滤隐藏），用于节点显示管理
   */
  protected function getNodeManageData(User $user): array
  {
    $servers = ServerService::getAvailableServers($user, false);
    $hidden = DB::table('v2_user_hidden_servers')
      ->where('user_id', $user->id)
      ->pluck('server_id')
      ->map(fn($id) => (int) $id)
      ->all();

    return [$servers, array_flip($hidden)];
  }

  /**
   * 分段发送长列表，避免超出 Telegram 消息长度限制
   */
  protected function sendLongMessage(object $msg, array $lines): void
  {
    $chunk = [];
    $length = 0;
    foreach ($lines as $line) {
      if ($length + mb_strlen($line) > 3000) {
        $this->sendMessage($msg, implode("\n", $chunk));
        $chunk = [];
        $length = 0;
      }
      $chunk[] = $line;
      $length += mb_strlen($line) + 1;
    }
    if ($chunk) {
      $this->sendMessage($msg, implode("\n", $chunk));
    }
  }

  /**
   * 节点显示管理键盘：每个节点一个切换按钮
   */
  protected function buildNodesKeyboard(array $servers, array $hidden): array
  {
    $rows = [];
    foreach ($servers as $server) {
      $id = (int) $server['id'];
      $isHidden = isset($hidden[$id]);
      $name = $server['name'];
      $label = ($isHidden ? '🚫 ' : '✅ ') . $name;
      $rows[] = [[
        'text' => $label,
        'callback_data' => 'nd:t:' . $id,
      ]];
    }
    return $rows;
  }

  /**
   * 节点管理消息正文
   */
  protected function buildNodesText(array $servers, array $hidden): string
  {
    $visible = 0;
    foreach ($servers as $server) {
      if (!isset($hidden[(int) $server['id']])) {
        $visible++;
      }
    }
    $lines = [
      '📡 节点显示管理（✅显示 / 🚫隐藏）',
      '点击节点按钮切换显示/隐藏，至少保留 1 个可见节点',
      "当前可见：{$visible}/" . count($servers),
      '',
    ];
    foreach ($servers as $index => $server) {
      $id = (int) $server['id'];
      $mark = isset($hidden[$id]) ? '🚫' : '✅';
      $lines[] = ($index + 1) . '. ' . $mark . ' ' . $server['name'] . ' (ID ' . $id . ')';
    }
    $lines[] = '';
    $lines[] = '也可用命令：/hide 编号　/show 编号　/hide all　/show all';
    $lines[] = '修改后请更新订阅生效';
    return implode("\n", $lines);
  }

  /**
   * 发送节点管理面板（文字 + 按钮）
   */
  protected function sendNodesPanel(object $msg, User $user): void
  {
    [$servers, $hidden] = $this->getNodeManageData($user);
    if (count($servers) === 0) {
      $this->sendMessage($msg, '您当前没有可用节点');
      return;
    }

    $this->telegramService->sendMessageWithKeyboard(
      $msg->chat_id,
      $this->buildNodesText($servers, $hidden),
      $this->buildNodesKeyboard($servers, $hidden),
      'markdown'
    );
  }

  public function handleNodesCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $this->sendNodesPanel($msg, $user);
  }

  /**
   * 处理 inline keyboard 回调
   */
  protected function handleCallbackQuery(object $msg): bool
  {
    $data = $msg->callback_data ?? '';
    $parts = explode(':', $data);
    $prefix = $parts[0] ?? '';
    $action = $parts[1] ?? '';
    $target = $parts[2] ?? '';

    if ($prefix !== 'nd' && $prefix !== 'sw') {
      return false;
    }

    if (!($msg->is_private ?? false)) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '请在私聊中使用', true);
      return true;
    }

    $user = User::where('telegram_id', $msg->chat_id)->first();
    if (!$user) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '请先绑定账号', true);
      return true;
    }

    if ($prefix === 'sw') {
      $this->handleSwitchCallback($msg, $user, $action, $target);
      return true;
    }

    $this->handleNodesCallback($msg, $user, $action, $target);
    return true;
  }

  protected function handleSwitchCallback(object $msg, User $user, string $action, string $target): void
  {
    if ($action !== 'p') {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '未知操作', true);
      return;
    }

    [$currentPlan, $candidates] = $this->getSwitchCandidates($user);
    if (!$currentPlan) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '当前套餐不存在', true);
      return;
    }

    $targetPlan = $candidates->firstWhere('id', (int) $target);
    if (!$targetPlan) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '该套餐不可切换', true);
      return;
    }

    [$ok, $text] = $this->performPlanSwitch($user, $currentPlan, $targetPlan, (int) $msg->chat_id);

    $this->telegramService->answerCallbackQuery($msg->callback_id, $ok ? '切换成功' : '切换失败');

    $this->telegramService->editMessageText(
      $msg->chat_id,
      (int) $msg->message_id,
      $text,
      null,
      'markdown'
    );
  }

  protected function handleNodesCallback(object $msg, User $user, string $action, string $target): void
  {
    if ($action !== 't') {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '未知操作', true);
      return;
    }

    $serverId = (int) $target;
    [$servers, $hidden] = $this->getNodeManageData($user);

    $found = null;
    foreach ($servers as $server) {
      if ((int) $server['id'] === $serverId) {
        $found = $server;
        break;
      }
    }
    if (!$found) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '节点不存在', true);
      return;
    }

    $isHidden = isset($hidden[$serverId]);
    $visibleCount = count($servers) - count($hidden);

    if (!$isHidden) {
      if ($visibleCount <= 1) {
        $this->telegramService->answerCallbackQuery($msg->callback_id, '至少保留 1 个可见节点', true);
        return;
      }
      DB::table('v2_user_hidden_servers')->insertOrIgnore([
        'user_id' => $user->id,
        'server_id' => $serverId,
        'created_at' => time(),
      ]);
      $this->telegramService->answerCallbackQuery($msg->callback_id, '已隐藏');
    } else {
      DB::table('v2_user_hidden_servers')
        ->where('user_id', $user->id)
        ->where('server_id', $serverId)
        ->delete();
      $this->telegramService->answerCallbackQuery($msg->callback_id, '已显示');
    }

    [$servers, $hidden] = $this->getNodeManageData($user);
    $this->telegramService->editMessageText(
      $msg->chat_id,
      (int) $msg->message_id,
      $this->buildNodesText($servers, $hidden),
      $this->buildNodesKeyboard($servers, $hidden),
      'markdown'
    );
  }

  public function handleHideNodeCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $args = $msg->args ?? [];
    if (count($args) === 0) {
      $this->sendMessage($msg, '用法：/hide 编号 或 /hide all（先发送 /nodes 查看编号）');
      return;
    }

    [$servers, $hidden] = $this->getNodeManageData($user);
    $visible = array_filter($servers, fn($server) => !isset($hidden[(int) $server['id']]));

    if (strtolower(trim($args[0])) === 'all') {
      if (count($visible) <= 1) {
        $this->sendMessage($msg, '至少需要保留 1 个可见节点');
        return;
      }
      $keep = (int) reset($visible)['id'];
      $count = 0;
      foreach ($visible as $server) {
        $id = (int) $server['id'];
        if ($id === $keep) {
          continue;
        }
        DB::table('v2_user_hidden_servers')->insertOrIgnore([
          'user_id' => $user->id,
          'server_id' => $id,
          'created_at' => time(),
        ]);
        $count++;
      }
      $this->sendMessage($msg, "🚫 已隐藏 {$count} 个节点（保留 1 个可见）\n请更新订阅生效");
      $this->handleNodesCommand($msg);
      return;
    }

    $index = (int) $args[0];
    if ($index < 1 || $index > count($servers)) {
      $this->sendMessage($msg, '无效编号，请发送 /nodes 查看列表');
      return;
    }

    $server = $servers[$index - 1];
    $id = (int) $server['id'];
    if (isset($hidden[$id])) {
      $this->sendMessage($msg, '该节点已经是隐藏状态');
      return;
    }
    if (count($visible) <= 1) {
      $this->sendMessage($msg, '至少需要保留 1 个可见节点');
      return;
    }

    DB::table('v2_user_hidden_servers')->insertOrIgnore([
      'user_id' => $user->id,
      'server_id' => $id,
      'created_at' => time(),
    ]);

    $this->sendMessage($msg, "🚫 已隐藏：{$server['name']}\n请更新订阅生效");
    $this->handleNodesCommand($msg);
  }

  public function handleShowNodeCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $args = $msg->args ?? [];
    if (count($args) === 0) {
      $this->sendMessage($msg, '用法：/show 编号 或 /show all（先发送 /nodes 查看编号）');
      return;
    }

    [$servers, $hidden] = $this->getNodeManageData($user);

    if (strtolower(trim($args[0])) === 'all') {
      $count = DB::table('v2_user_hidden_servers')->where('user_id', $user->id)->delete();
      $this->sendMessage($msg, "✅ 已显示全部节点（恢复 {$count} 个）\n请更新订阅生效");
      $this->handleNodesCommand($msg);
      return;
    }

    $index = (int) $args[0];
    if ($index < 1 || $index > count($servers)) {
      $this->sendMessage($msg, '无效编号，请发送 /nodes 查看列表');
      return;
    }

    $server = $servers[$index - 1];
    $id = (int) $server['id'];
    if (!isset($hidden[$id])) {
      $this->sendMessage($msg, '该节点已经是显示状态');
      return;
    }

    DB::table('v2_user_hidden_servers')
      ->where('user_id', $user->id)
      ->where('server_id', $id)
      ->delete();

    $this->sendMessage($msg, "✅ 已显示：{$server['name']}\n请更新订阅生效");
    $this->handleNodesCommand($msg);
  }

  public function handleUnbindCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $user->telegram_id = null;
    if (!$user->save()) {
      $this->sendMessage($msg, '解绑失败');
      return;
    }

    $this->sendMessage($msg, '解绑成功');
  }

  public function handleTicketReply(object $msg, array $matches): void
  {
    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    if (!isset($matches[2]) || !is_numeric($matches[2])) {
      Log::warning('Telegram 工单回复正则未匹配到工单ID', ['matches' => $matches, 'msg' => $msg]);
      $this->sendMessage($msg, '未能识别工单ID，请直接回复工单提醒消息。');
      return;
    }

    $ticketId = (int) $matches[2];
    $ticket = Ticket::where('id', $ticketId)->first();
    if (!$ticket) {
      $this->sendMessage($msg, '工单不存在');
      return;
    }

    $ticketService = new TicketService();
    $ticketService->replyByAdmin(
      $ticketId,
      $msg->text,
      $user->id
    );

    $this->sendMessage($msg, "工单 #{$ticketId} 回复成功");
  }

  /**
   * 添加 Bot 命令到命令列表
   */
  public function addBotCommands(array $commands): array
  {
    foreach ($this->commandConfigs as $command => $config) {
      $commands[] = [
        'command' => $command,
        'description' => $config['description']
      ];
    }

    return $commands;
  }

  private function transferToGBString(float $transfer_enable, int $decimals = 2): string
  {
    return number_format(Helper::transferToGB($transfer_enable), $decimals, '.', '');
  }

}