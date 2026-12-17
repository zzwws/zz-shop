<?php

namespace app\common\service;

use think\facade\Db;

/**
 * 商品购买字段：商家可为商品配置最多 10 个购买前需填写的字段。
 * 字段类型只支持普通文本与选项（单行文本/多行文本/下拉选项/数字），不收集密码、验证码等敏感凭据；
 * 字段定义、提交内容与订单快照都在服务端复核，关闭后台开放开关后已有配置仍强制校验。
 */
class ShopPurchaseFields
{
    /** 支持的字段类型：text 单行文本、textarea 多行文本、select 下拉选项、number 数字 */
    const TYPES = ['text', 'textarea', 'select', 'number'];

    /** 单个商品最多字段数、文本长度、下拉选项数与单选项长度、填写提示长度 */
    const MAX_FIELDS = 10;
    const MAX_TEXT = 500;
    const MAX_OPTIONS = 20;
    const MAX_OPTION_LENGTH = 60;
    const MAX_PLACEHOLDER_LENGTH = 60;

    /** 同时检查两张表，避免只迁移一半时产生无法保存的订单。 */
    public static function supported(): bool
    {
        $found = [];
        foreach (['shop_commodity' => 'purchase_fields', 'shop_order' => 'purchase_data'] as $table => $column) {
            $schema = Db::connect()->getSchemaInfo(Db::name($table)->getTable(), true);
            $found[] = isset($schema['type'][$column]);
        }
        if ($found[0] !== $found[1]) throw new \DomainException('购买字段数据库升级未完成，请联系管理员');
        return $found[0];
    }

    /** 后台店铺配置开关（shop_purchase_form_enable）只控制新增/修改字段配置；已有配置始终校验。 */
    public static function enabled(): bool
    {
        return (string)get_setting('shop_purchase_form_enable') === '1';
    }

    /**
     * 归一化并校验字段定义（商品配置与订单快照共用）。
     * 稳定 ID 与展示名称分离，防止改名后混淆提交内容；缺省 type 兼容历史纯文本配置。
     * 快照条目额外带 value，供重试比对与详情回显，定义输出不包含 value。
     * @param mixed $fields 字段数组（配置或快照）
     * @return array [{id,label,required,type,placeholder,options}, ...]
     * @throws \DomainException 格式不合法
     */
    public static function definitions(mixed $fields): array
    {
        if (!is_array($fields) || !array_is_list($fields) || count($fields) > self::MAX_FIELDS) {
            throw new \DomainException('购买字段格式错误，最多设置10项');
        }
        $result = [];
        $seen = [];
        foreach ($fields as $field) {
            if (!is_array($field) || count(array_diff(array_keys($field), ['id', 'label', 'required', 'type', 'placeholder', 'options', 'value'])) > 0
                || !is_string($field['id'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $field['id'])
                || !is_string($field['label'] ?? null) || !in_array($field['required'] ?? null, [0, 1, '0', '1'], true)) {
                throw new \DomainException('购买字段格式错误');
            }
            $label = trim($field['label']);
            if ($label === '' || mb_strlen($label) > 40 || isset($seen[$field['id']])) {
                throw new \DomainException('字段名称不能为空或超过40字，字段编号不能重复');
            }
            $type = array_key_exists('type', $field) && $field['type'] !== null && $field['type'] !== '' ? $field['type'] : 'text';
            if (!is_string($type) || !in_array($type, self::TYPES, true)) {
                throw new \DomainException('字段类型不支持：' . $label);
            }
            $placeholder = $field['placeholder'] ?? '';
            if (!is_string($placeholder) || mb_strlen(trim($placeholder)) > self::MAX_PLACEHOLDER_LENGTH) {
                throw new \DomainException('填写提示不能超过60字：' . $label);
            }
            $placeholder = trim($placeholder);
            $options = [];
            if ($type === 'select') {
                $rawOptions = $field['options'] ?? [];
                if (!is_array($rawOptions) || !array_is_list($rawOptions)
                    || count($rawOptions) < 2 || count($rawOptions) > self::MAX_OPTIONS) {
                    throw new \DomainException('下拉选项需设置2-20项：' . $label);
                }
                foreach ($rawOptions as $option) {
                    if (!is_string($option)) {
                        throw new \DomainException('下拉选项格式错误：' . $label);
                    }
                    $option = trim($option);
                    if ($option === '' || mb_strlen($option) > self::MAX_OPTION_LENGTH) {
                        throw new \DomainException('下拉选项不能为空且不超过60字：' . $label);
                    }
                    if (in_array($option, $options, true)) {
                        throw new \DomainException('下拉选项不能重复：' . $label);
                    }
                    $options[] = $option;
                }
            } elseif ($type === 'number') {
                // 数字字段不使用填写提示
                $placeholder = '';
            }
            $seen[$field['id']] = true;
            $result[] = [
                'id' => $field['id'],
                'label' => $label,
                'required' => (int)$field['required'],
                'type' => $type,
                'placeholder' => $placeholder,
                'options' => $options,
            ];
        }
        return $result;
    }

    /** 数据库配置损坏时拒绝下单，不能静默退回无字段商品。 */
    public static function decode(mixed $json): array
    {
        if ($json === null || $json === '') return [];
        $data = is_array($json) ? $json : json_decode((string)$json, true);
        return self::definitions($data);
    }

    /** 表单版本绑定完整字段定义，配置变更后要求买家刷新确认。 */
    public static function version(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * 按当前锁定配置构建快照；按字段类型复核内容，拒绝多余字段、非文本与非法值。
     * 快照保存提交时的完整定义（label/required/type/placeholder/options）与 value，
     * 商家后续改名或改类型不影响历史订单与幂等重试。
     * @param array $fields 字段定义
     * @param mixed $values 买家提交值（{字段ID: 文本}）
     * @param mixed $version 买家提交时的表单版本
     * @return array [{id,label,required,type,placeholder,options,value}, ...]
     * @throws \DomainException 内容不合法
     */
    public static function snapshot(array $fields, mixed $values, mixed $version): array
    {
        if (!$fields && ($values === null || $values === [])) {
            if ($version !== null && (!is_string($version) || !hash_equals(self::version([]), $version))) {
                throw new \DomainException('商品购买信息已更新，请刷新商品页面后重新填写');
            }
            return [];
        }
        if (!is_string($version) || !hash_equals(self::version($fields), $version)) {
            throw new \DomainException('商品购买信息已更新，请刷新商品页面后重新填写');
        }
        $values ??= [];
        if (!is_array($values) || array_diff(array_keys($values), array_column($fields, 'id'))) {
            throw new \DomainException('购买信息格式错误，请刷新后重试');
        }
        $snapshot = [];
        foreach ($fields as $field) {
            $raw = array_key_exists($field['id'], $values) ? $values[$field['id']] : '';
            if (!is_string($raw)) throw new \DomainException('购买信息须为文本');
            if (mb_strlen($raw) > self::MAX_TEXT) throw new \DomainException('购买信息须为500字以内的文本');
            $value = trim($raw);
            if ($value === '') {
                if ($field['required']) {
                    throw new \DomainException($field['type'] === 'select' ? '请选择' . $field['label'] : '请填写' . $field['label']);
                }
            } else {
                if ($field['type'] === 'number' && !preg_match('/^\d{1,12}$/D', $value)) {
                    throw new \DomainException('请填写正确的数字：' . $field['label']);
                }
                if ($field['type'] === 'select' && !in_array($value, $field['options'], true)) {
                    throw new \DomainException('请选择有效的' . $field['label']);
                }
            }
            $snapshot[] = $field + ['value' => $value];
        }
        return $snapshot;
    }

    /**
     * 从历史快照提取字段配置，用于幂等重试，不受商家后续修改影响。
     * 兼容升级前不含 type/placeholder/options 的快照：按单行文本补齐默认值。
     * @param mixed $json 订单内已存 purchase_data JSON
     * @param mixed $values 本次重试提交的值
     * @param mixed $version 本次重试提交的版本
     * @return array 校验通过的快照
     * @throws \DomainException 与已有订单不一致
     */
    public static function retrySnapshot(mixed $json, mixed $values, mixed $version): array
    {
        $saved = $json ? json_decode((string)$json, true) : [];
        if (!is_array($saved)) throw new \DomainException('订单购买信息异常');
        $fields = self::definitions($saved);
        if (!$fields) {
            $snapshot = self::snapshot([], $values, $version);
            if ($snapshot !== []) throw new \DomainException('订单购买信息异常');
            return $snapshot;
        }
        $snapshot = self::snapshot($fields, $values, $version);
        if ($snapshot !== self::storedSnapshot($saved)) throw new \DomainException('购买信息与已有订单不一致，请重新下单');
        return $snapshot;
    }

    /**
     * 详情回显用：解码订单已存快照并归一化字段类型；历史纯文本快照按单行文本补齐，损坏时返回空数组。
     * @param mixed $json 订单内已存 purchase_data JSON 或数组
     * @return array [{id,label,required,type,placeholder,options,value}, ...]
     */
    public static function display(mixed $json): array
    {
        if ($json === null || $json === '') return [];
        $saved = is_array($json) ? $json : json_decode((string)$json, true);
        if (!is_array($saved)) return [];
        try {
            return self::storedSnapshot($saved);
        } catch (\DomainException $e) {
            return [];
        }
    }

    /**
     * 把已保存快照归一化为当前格式（用于重试比对与详情回显）；
     * 历史快照缺少 type/placeholder/options 时按单行文本补齐，其余内容必须完整合法。
     * @param array $saved 已解码的 purchase_data 数组
     * @return array [{id,label,required,type,placeholder,options,value}, ...]
     * @throws \DomainException 快照异常
     */
    public static function storedSnapshot(array $saved): array
    {
        if (!array_is_list($saved)) throw new \DomainException('订单购买信息异常');
        $fields = self::definitions($saved);
        $result = [];
        foreach ($saved as $index => $entry) {
            if (!is_array($entry) || !array_key_exists('value', $entry) || !is_string($entry['value'])) {
                throw new \DomainException('订单购买信息异常');
            }
            $result[] = $fields[$index] + ['value' => $entry['value']];
        }
        return $result;
    }
}
