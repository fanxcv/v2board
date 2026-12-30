<?php

namespace App\Console\Commands;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Symfony\Component\Yaml\Yaml;

class InspectSubscription extends Command
{
    protected $signature = 'v2board:subscription {group=Fan} {--pipe-config} {--json} {--visibility-only} {--audit-token-stdin}';
    protected $description = '本机订阅诊断；默认只输出脱敏汇总，pipe-config 含 UUID，仅可接内存管道';

    public function handle()
    {
        try {
            if ($this->option('audit-token-stdin')) {
                $token = trim(stream_get_contents(STDIN, 129));
                if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $token)) {
                    throw new \RuntimeException('无效 token 格式');
                }
                $account = User::where('token', $token)->first(['id', 'banned', 'u', 'd', 'transfer_enable', 'expired_at']);
                $this->line(json_encode([
                    'matched' => $account !== null,
                    'available' => $account !== null && (new UserService())->isAvailable($account),
                ], JSON_THROW_ON_ERROR));
                return 0;
            }
            $group = ServerGroup::where('name', $this->argument('group'))->firstOrFail();
            if ($this->option('visibility-only')) {
                $servers = (new ServerService())->getAvailableServers(new User(['id' => 0, 'group_id' => $group->id]));
                $this->line(json_encode([
                    'group' => $group->name,
                    'nodes' => array_map(function ($server) {
                        return ['type' => $server['type'], 'id' => $server['id'], 'name' => $server['name'], 'parent_id' => $server['parent_id']];
                    }, $servers),
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                return 0;
            }
            $user = User::where('group_id', $group->id)->where('banned', 0)
                ->whereRaw('u + d < transfer_enable')->where(function ($query) {
                    $query->whereNull('expired_at')->orWhere('expired_at', '>=', time());
                })->orderBy('id')->firstOrFail();
            $request = Request::create('/api/v1/client/subscribe', 'GET', ['flag' => 'clash.meta']);
            $request->user = $user;
            $response = (new ClientController())->subscribe($request);
            $yaml = is_object($response) && method_exists($response, 'getContent') ? $response->getContent() : (string) $response;
            $config = Yaml::parse($yaml);
            if (!isset($config['proxies']) || !is_array($config['proxies'])) {
                throw new \RuntimeException('订阅未生成有效 proxies，未输出响应正文');
            }
            if ($this->option('pipe-config')) {
                if (function_exists('stream_isatty') && stream_isatty(STDOUT)) {
                    throw new \RuntimeException('拒绝将含用户 UUID 的订阅输出到终端');
                }
                $this->output->write($this->option('json') ? json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $yaml, false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                return 0;
            }
            $protocols = [];
            $http = 0;
            $missingSni = 0;
            foreach ($config['proxies'] as $proxy) {
                $protocols[$proxy['type']] = ($protocols[$proxy['type']] ?? 0) + 1;
                if (empty($proxy['tls']) && (int) $proxy['port'] === 80) $http++;
                if (!empty($proxy['tls']) && empty($proxy['servername'])) $missingSni++;
            }
            $this->line(json_encode(['group' => $group->name, 'proxies' => count($config['proxies']), 'protocols' => $protocols, 'http' => $http, 'missing_sni' => $missingSni], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return 0;
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->error('订阅数据库读取失败，SQLSTATE=' . $exception->getCode() . '；参数已隐去');
            return 1;
        } catch (\Throwable $exception) {
            $this->error('订阅诊断失败（' . get_class($exception) . '），未输出用户数据');
            return 1;
        }
    }
}
