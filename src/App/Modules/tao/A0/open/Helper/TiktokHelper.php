<?php

namespace App\Modules\tao\A0\open\Helper;

use Phax\Support\Exception\BusinessException;

class TiktokHelper
{
    /**
     * 对抖音服务端 OpenAPI 返回值做统一校验，返回 data 部分。
     *
     * 抖音的返回有两套写法：
     * - 新版：{"data": {...}, "err_no": 0, "err_tips": "success"}
     * - 部分老接口只有 err_no，没有 err_tips
     * 因此不能只判断 err_tips，也不能假设字段一定存在。
     *
     * @param mixed $response Symfony Response，或已经解析好的数组
     * @return mixed
     */
    public function openAPIResponseResult($response): mixed
    {
        if (is_array($response)) {
            $payload = $response;
        } else {
            try {
                $payload = $response->toArray(false);
            } catch (\Throwable $e) {
                // 常见于被重定向到 HTML 页面、或网关返回非 JSON
                throw new BusinessException('抖音接口返回非 JSON：' . $e->getMessage());
            }
        }

        if (!is_array($payload)) {
            throw new BusinessException('抖音接口返回格式错误');
        }

        $errNo = $payload['err_no'] ?? null;
        $errTips = (string)($payload['err_tips'] ?? '');
        if ($errNo !== 0 || ($errTips !== '' && $errTips !== 'success')) {
            $reason = $errTips !== '' ? $errTips : ('err_no=' . var_export($errNo, true));
            throw new BusinessException('抖音接口错误：' . $reason);
        }

        if (!isset($payload['data']) || !is_array($payload['data'])) {
            throw new BusinessException('抖音接口未返回 data');
        }

        return $payload['data'];
    }
}
