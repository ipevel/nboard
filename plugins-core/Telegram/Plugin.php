<?php

namespace Plugin\Telegram;

use App\Models\InviteCode;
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
use App\Services\UserService;
use App\Services\Auth\LoginService;
use App\Services\Auth\RegisterService;
use App\Utils\Helper;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Plugin extends AbstractPlugin
{
  protected array $commands = [];
  protected TelegramService $telegramService;

  protected array $commandConfigs = [
    '/start' => ['description' => '开始使用', 'handler' => 'handleStartCommand'],
    '/bind' => ['description' => '绑定账号', 'handler' => 'handleBindCommand'],
    '/register' => ['description' => '注册账号', 'handler' => 'handleRegisterCommand'],
    '/buy' => ['description' => '购买套餐', 'handler' => 'handleBuyCommand'],
    '/traffic' => ['description' => '账号与流量', 'handler' => 'handleTrafficCommand'],
    '/notify' => ['description' => '通知设置', 'handler' => 'handleNotifyCommand'],
    '/getlatesturl' => ['description' => '获取订阅链接', 'handler' => 'handleGetLatestUrlCommand'],
    '/switch' => ['description' => '切换同价套餐', 'handler' => 'handleSwitchPlanCommand'],
    '/nodes' => ['description' => '节点显示管理', 'handler' => 'handleNodesCommand'],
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
      if ($this->handleRegisterFlow($msg)) {
        return true;
      }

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

    $used = $user->u + $user->d;
    $total = $user->transfer_enable;
    $remaining = max(0, $total - $used);
    $percent = $total > 0 ? round($used / $total * 100, 2) : 0;

    $planName = $user->plan_id ? (Plan::find($user->plan_id)?->name ?? '未知套餐') : '无套餐';
    $expireText = $user->expired_at ? date('Y-m-d H:i', $user->expired_at) : '长期有效';
    if ($user->expired_at) {
      $days = max(0, (int) ceil(($user->expired_at - time()) / 86400));
      $expireText .= "（剩余 {$days} 天）";
    }
    $resetText = $user->next_reset_at
      ? date('Y-m-d H:i', $user->next_reset_at)
      : '不重置';
    $deviceText = $user->device_limit > 0 ? $user->device_limit . ' 台' : '不限';
    $symbol = admin_setting('currency_symbol', '¥');

    $lines = [
      '📊 账号与流量',
      '',
      '📧 邮箱：' . $user->email,
      "📦 套餐：{$planName}",
      "⏳ 到期：{$expireText}",
      "🔄 下次重置：{$resetText}",
      "📱 设备上限：{$deviceText}",
      "💳 余额：{$symbol}" . number_format($user->balance / 100, 2, '.', ''),
      "💰 佣金：{$symbol}" . number_format($user->commission_balance / 100, 2, '.', ''),
      '',
      '📡 流量使用情况',
      "已用流量：{$this->transferToGBString($used)}GB",
      "总流量：{$this->transferToGBString($total)}GB",
      "剩余流量：{$this->transferToGBString($remaining)}GB",
      "使用率：{$percent}%",
      '',
      '发送 /notify 设置通知',
    ];

    $this->sendMessage($msg, implode("\n", $lines));
  }

  protected function buildNotifyText(User $user): string
  {
    $expire = $user->remind_expire ? '已开启' : '已关闭';
    $traffic = $user->remind_traffic ? '已开启' : '已关闭';
    $daily = $user->telegram_daily_report ? '已开启' : '已关闭';

    return "⚙️ 通知设置\n\n"
      . "🔔 到期提醒：{$expire}\n"
      . "📡 流量提醒：{$traffic}\n"
      . "📊 每日流量日报：{$daily}\n\n"
      . "规则：到期前 24 小时提醒；流量用到 80% 提醒；日报每天 09:00 推送昨日用量。\n"
      . "点击按钮切换开关";
  }

  protected function buildNotifyKeyboard(User $user): array
  {
    $mark = fn($enabled) => $enabled ? '✅' : '🚫';
    return [
      [['text' => '到期提醒 ' . $mark($user->remind_expire), 'callback_data' => 'nt:e']],
      [['text' => '流量提醒 ' . $mark($user->remind_traffic), 'callback_data' => 'nt:t']],
      [['text' => '每日流量日报 ' . $mark($user->telegram_daily_report), 'callback_data' => 'nt:d']],
    ];
  }

  public function handleNotifyCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $this->telegramService->sendMessageWithKeyboard(
      $msg->chat_id,
      $this->buildNotifyText($user),
      $this->buildNotifyKeyboard($user),
      'markdown'
    );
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

    $lines = ["📦 当前套餐：{$currentPlan->name}", '', '可切换的同价套餐：'];
    foreach ($candidates as $plan) {
      $lines[] = '• ' . $plan->name;
    }
    $lines[] = '';
    $lines[] = '点击下方按钮切换（每 7 天限 1 次）';

    $this->telegramService->sendMessageWithKeyboard(
      $msg->chat_id,
      implode("\n", $lines),
      $this->buildSwitchKeyboard($candidates),
      'markdown'
    );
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
      '点击下方节点按钮切换显示/隐藏，至少保留 1 个可见节点',
      '',
      "当前可见：{$visible}/" . count($servers),
      '',
      '修改后请更新订阅生效',
    ];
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

    if ($prefix !== 'nd' && $prefix !== 'sw' && $prefix !== 'nt' && $prefix !== 'buy') {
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

    if ($prefix === 'nt') {
      $this->handleNotifyCallback($msg, $user, $action);
      return true;
    }

    if ($prefix === 'buy') {
      $this->handleBuyCallback($msg, $user, $action, $target);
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

  protected function handleNotifyCallback(object $msg, User $user, string $action): void
  {
    $field = match ($action) {
      'e' => 'remind_expire',
      't' => 'remind_traffic',
      'd' => 'telegram_daily_report',
      default => null,
    };

    if (!$field) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '未知操作', true);
      return;
    }

    $user->{$field} = !$user->{$field};
    if (!$user->save()) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '保存失败', true);
      return;
    }

    $label = match ($action) {
      'e' => '到期提醒',
      't' => '流量提醒',
      'd' => '每日流量日报',
    };
    $state = $user->{$field} ? '已开启' : '已关闭';

    $this->telegramService->answerCallbackQuery($msg->callback_id, "{$label}{$state}");
    $this->telegramService->editMessageText(
      $msg->chat_id,
      (int) $msg->message_id,
      $this->buildNotifyText($user),
      $this->buildNotifyKeyboard($user),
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
   * 注册流程状态拦截（/register 多步输入、/cancel）
   */
  protected function handleRegisterFlow(object $msg): bool
  {
    if (($msg->message_type ?? '') !== 'message' || empty($msg->is_private)) {
      return false;
    }

    $stateKey = 'tg_register_state_' . $msg->chat_id;
    $text = trim((string) ($msg->text ?? ''));

    if (str_starts_with($text, '/')) {
      if (($msg->command ?? '') === '/cancel') {
        $had = Cache::pull($stateKey);
        $this->telegramService->sendMessage($msg->chat_id, $had ? '已取消' : '当前没有进行中的操作', '');
        return true;
      }
      if (($msg->command ?? '') !== '/register') {
        Cache::forget($stateKey);
      }
      return false;
    }

    $state = Cache::get($stateKey);
    if (!is_array($state)) {
      return false;
    }

    $this->handleRegisterInput($msg, $state, $stateKey);
    return true;
  }

  public function handleRegisterCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $chatId = (int) $msg->chat_id;
    if (User::where('telegram_id', $chatId)->exists()) {
      $this->telegramService->sendMessage($chatId, '当前 Telegram 已绑定账号。如需注册新账号，请先发送 /unbind 解绑', '');
      return;
    }
    if ((int) admin_setting('stop_register', 0)) {
      $this->telegramService->sendMessage($chatId, '注册已关闭', '');
      return;
    }

    Cache::put('tg_register_state_' . $chatId, ['step' => 'email'], 600);
    $this->telegramService->sendMessage(
      $chatId,
      "📝 注册账号\n\n请发送要注册的邮箱\n（发送 /cancel 可取消）",
      ''
    );
  }

  protected function handleRegisterInput(object $msg, array $state, string $stateKey): void
  {
    $text = trim((string) ($msg->text ?? ''));
    $step = $state['step'] ?? 'email';
    $chatId = (int) $msg->chat_id;

    if ((int) admin_setting('stop_register', 0)) {
      Cache::forget($stateKey);
      $this->telegramService->sendMessage($chatId, '注册已关闭', '');
      return;
    }

    if ($step === 'email') {
      if (mb_strlen($text) > 64 || !filter_var($text, FILTER_VALIDATE_EMAIL)) {
        $this->telegramService->sendMessage($chatId, '邮箱格式不正确，请重新发送邮箱', '');
        return;
      }

      $email = User::normalizeEmail($text);
      if (User::byEmail($email)->exists()) {
        $this->telegramService->sendMessage($chatId, '该邮箱已经注册过，请换一个邮箱，或发送 /cancel 取消', '');
        return;
      }

      $state['email'] = $email;
      if ((int) admin_setting('invite_force', 0)) {
        $state['step'] = 'invite';
        Cache::put($stateKey, $state, 600);
        $this->telegramService->sendMessage($chatId, "请发送邀请码\n（发送 /cancel 可取消）", '');
        return;
      }

      $state['step'] = 'password';
      Cache::put($stateKey, $state, 600);
      $this->telegramService->sendMessage(
        $chatId,
        "请发送密码（至少 8 位）\n为保护账号安全，发送后我会立即删除这条消息",
        ''
      );
      return;
    }

    if ($step === 'invite') {
      $code = trim($text);
      $valid = InviteCode::where('code', $code)->where('status', InviteCode::STATUS_UNUSED)->exists();
      if (!$valid) {
        $this->telegramService->sendMessage($chatId, '邀请码无效，请重新发送，或发送 /cancel 取消', '');
        return;
      }
      $state['invite_code'] = $code;
      $state['step'] = 'password';
      Cache::put($stateKey, $state, 600);
      $this->telegramService->sendMessage(
        $chatId,
        "请发送密码（至少 8 位）\n为保护账号安全，发送后我会立即删除这条消息",
        ''
      );
      return;
    }

    // 密码步骤
    if (strlen($text) < 8) {
      $this->telegramService->sendMessage($chatId, '密码至少需要 8 位，请重新发送', '');
      return;
    }

    try {
      $this->telegramService->deleteMessage($chatId, (int) $msg->message_id);
    } catch (\Throwable $e) {
      Log::warning('删除密码消息失败', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
    }

    Cache::forget($stateKey);
    $this->registerTelegramUser($msg, $state, $text);
  }

  protected function registerTelegramUser(object $msg, array $state, string $password): void
  {
    $chatId = (int) $msg->chat_id;
    if (User::where('telegram_id', $chatId)->exists()) {
      $this->telegramService->sendMessage($chatId, '当前 Telegram 已绑定账号，请先 /unbind 后再注册', '');
      return;
    }
    if ((int) admin_setting('stop_register', 0)) {
      $this->telegramService->sendMessage($chatId, '注册已关闭', '');
      return;
    }

    $email = (string) ($state['email'] ?? '');
    if ($email === '' || User::byEmail($email)->exists()) {
      $this->telegramService->sendMessage($chatId, '该邮箱已经注册过，请重新发送 /register', '');
      return;
    }

    $inviteUserId = null;
    if (!empty($state['invite_code'])) {
      try {
        $inviteUserId = app(RegisterService::class)->handleInviteCode($state['invite_code']);
      } catch (\Throwable $e) {
        $this->telegramService->sendMessage($chatId, '邀请码无效，请重新发送 /register', '');
        return;
      }
    }

    $userService = app(UserService::class);
    $user = $userService->createUser([
      'email' => $email,
      'password' => $password,
      'invite_user_id' => $inviteUserId,
      'telegram_id' => $chatId,
    ]);
    $user->telegram_daily_report = true;

    try {
      if (!$user->save()) {
        $this->telegramService->sendMessage($chatId, '注册失败，请稍后重试', '');
        return;
      }
    } catch (UniqueConstraintViolationException $e) {
      $this->telegramService->sendMessage($chatId, '该邮箱已经注册过，请重新发送 /register', '');
      return;
    }

    HookManager::call('user.register.after', $user);

    $planName = $user->plan_id ? (Plan::find($user->plan_id)?->name ?? '未知套餐') : '暂无套餐';
    $quick = app(LoginService::class)->generateQuickLoginUrl($user);

    $lines = [
      '✅ 注册成功',
      '',
      '📧 邮箱：' . $user->email,
      '📦 套餐：' . $planName,
      '',
    ];
    if ($user->plan_id) {
      $lines[] = '🔗 订阅链接：';
      $lines[] = Helper::getSubscribeUrl($user->token);
      $lines[] = '';
    } else {
      $lines[] = '购买套餐后可获取订阅链接，发送 /buy 查看可购买套餐';
      $lines[] = '';
    }
    if ($quick) {
      $lines[] = '🔐 一键登录面板（60 秒内有效）：';
      $lines[] = $quick;
      $lines[] = '';
    }
    if ($user->plan_id) {
      $lines[] = '发送 /buy 查看更多套餐';
    }

    $this->telegramService->sendMessage($chatId, implode("\n", $lines), '');
  }

  /**
   * 套餐周期显示
   */
  protected function periodLabels(): array
  {
    return [
      'monthly' => '月付',
      'quarterly' => '季付',
      'half_yearly' => '半年付',
      'yearly' => '年付',
      'two_yearly' => '两年付',
      'three_yearly' => '三年付',
      'onetime' => '一次性',
    ];
  }

  protected function periodShort(): array
  {
    return [
      'monthly' => '月',
      'quarterly' => '季',
      'half_yearly' => '半年',
      'yearly' => '年',
      'two_yearly' => '2年',
      'three_yearly' => '3年',
      'onetime' => '一次性',
    ];
  }

  protected function periodDurations(): array
  {
    return [
      'monthly' => '1 个月',
      'quarterly' => '3 个月',
      'half_yearly' => '6 个月',
      'yearly' => '1 年',
      'two_yearly' => '2 年',
      'three_yearly' => '3 年',
      'onetime' => '一次性',
    ];
  }

  protected function getPlanPriceEntries(Plan $plan): array
  {
    $prices = is_array($plan->prices) ? $plan->prices : [];
    $out = [];
    foreach ($prices as $period => $value) {
      if ($period === Plan::PRICE_TYPE_RESET_TRAFFIC) {
        continue;
      }
      if ($value === null || $value === '' || !is_numeric($value)) {
        continue;
      }
      $out[$period] = $value;
    }
    return $out;
  }

  protected function formatPlanPrice($value): string
  {
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
  }

  protected function planCompactPrice(Plan $plan): string
  {
    $entries = $this->getPlanPriceEntries($plan);
    if (!$entries) {
      return '价格待定';
    }
    $short = $this->periodShort();
    $parts = [];
    foreach ($entries as $period => $value) {
      $parts[] = '¥' . $this->formatPlanPrice($value) . '/' . ($short[$period] ?? $period);
    }
    return implode(' ', $parts);
  }

  protected function planResetText(Plan $plan): string
  {
    return match ($plan->reset_traffic_method) {
      Plan::RESET_TRAFFIC_NEVER => '不重置',
      Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => '每月 1 日重置',
      Plan::RESET_TRAFFIC_MONTHLY => '按月重置',
      Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => '每年 1 月 1 日重置',
      Plan::RESET_TRAFFIC_YEARLY => '按年重置',
      default => '按系统规则重置',
    };
  }

  protected function getBuyPlans()
  {
    return Plan::query()
      ->where('sell', 1)
      ->where('show', 1)
      ->orderBy('sort')
      ->orderBy('id')
      ->get();
  }

  protected function buildBuyListKeyboard($plans): array
  {
    $rows = [];
    foreach ($plans as $plan) {
      $rows[] = [[
        'text' => $plan->name . ' · ' . $plan->transfer_enable . 'GB · ' . $this->planCompactPrice($plan),
        'callback_data' => 'buy:p:' . $plan->id,
      ]];
    }
    return $rows;
  }

  protected function buildBuyDetailText(User $user, Plan $plan): string
  {
    $esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $reset = $this->planResetText($plan);
    $devices = $plan->device_limit > 0 ? $plan->device_limit . ' 台' : '不限';
    $labels = $this->periodLabels();
    $durations = $this->periodDurations();
    $priceParts = [];
    $durationParts = [];
    foreach ($this->getPlanPriceEntries($plan) as $period => $value) {
      $priceParts[] = ($labels[$period] ?? $period) . ' ¥' . $this->formatPlanPrice($value);
      $durationParts[] = $durations[$period] ?? $period;
    }

    $lines = [
      '🧾 购买信息',
      '',
      '邮箱：' . $esc($user->email),
      '套餐：' . $esc($plan->name),
      '',
      '套餐详情',
      '💾 流量：' . $esc($plan->transfer_enable . 'GB（' . $reset . '）'),
      '📱 设备数：' . $esc($devices),
      '💰 价格：' . $esc($priceParts ? implode(' / ', $priceParts) : '待定'),
      '⏳ 有效期：' . $esc($durationParts ? implode(' / ', $durationParts) : '—'),
      '',
      '📌 开通步骤',
      '1️⃣ 点「复制邮箱 + 套餐」，复制你的开通信息',
      '2️⃣ 点「私聊群主」，把开通信息发过去',
      '3️⃣ 附上支付宝口令红包，核对后为你开通',
      '',
      '⚠️ 务必带上邮箱和套餐名，否则无法开通。',
    ];

    return implode("\n", $lines);
  }

  public function handleBuyCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = User::where('telegram_id', $msg->chat_id)->first();
    if (!$user) {
      $this->telegramService->sendMessage($msg->chat_id, '请先发送 /register 注册账号，或使用 /bind 绑定已有账号', '');
      return;
    }

    $plans = $this->getBuyPlans();
    if ($plans->isEmpty()) {
      $this->telegramService->sendMessage($msg->chat_id, '暂无可售套餐', '');
      return;
    }

    $this->telegramService->sendMessageWithKeyboard(
      $msg->chat_id,
      "💼 可购买套餐\n\n请选择你要购买的套餐：",
      $this->buildBuyListKeyboard($plans),
      ''
    );
  }

  protected function handleBuyCallback(object $msg, User $user, string $action, string $target): void
  {
    if ($action === 'list') {
      $plans = $this->getBuyPlans();
      if ($plans->isEmpty()) {
        $this->telegramService->answerCallbackQuery($msg->callback_id, '暂无可售套餐', true);
        return;
      }
      $this->telegramService->answerCallbackQuery($msg->callback_id, '');
      $this->telegramService->editMessageText(
        $msg->chat_id,
        (int) $msg->message_id,
        "💼 可购买套餐\n\n请选择你要购买的套餐：",
        $this->buildBuyListKeyboard($plans),
        ''
      );
      return;
    }

    if ($action !== 'p') {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '未知操作', true);
      return;
    }

    $plan = $this->getBuyPlans()->firstWhere('id', (int) $target);
    if (!$plan) {
      $this->telegramService->answerCallbackQuery($msg->callback_id, '套餐不存在或已下架', true);
      return;
    }

    try {
      DB::table('v2_plan_inquiries')->insert([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'plan_name' => $plan->name,
        'email' => $user->email,
        'created_at' => time(),
      ]);
    } catch (\Throwable $e) {
      Log::warning('记录购买意向失败', ['error' => $e->getMessage()]);
    }

    $this->telegramService->answerCallbackQuery($msg->callback_id, '');
    $this->telegramService->editMessageText(
      $msg->chat_id,
      (int) $msg->message_id,
      $this->buildBuyDetailText($user, $plan),
      [
        [[
          'text' => '📋 复制邮箱 + 套餐',
          'copy_text' => ['text' => "邮箱：{$user->email}\n套餐：{$plan->name}"],
        ]],
        [['text' => '💬 私聊群主', 'url' => 'https://t.me/lark_n?direct']],
        [['text' => '← 返回套餐列表', 'callback_data' => 'buy:list']],
      ],
      'HTML',
      true
    );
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