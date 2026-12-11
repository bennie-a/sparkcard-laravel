<?php

namespace App\Rules\Shipt;

use App\Enum\ShiptMethod;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Override;
use App\Services\Constant\ShiptConstant as SC;

/**
 * 実名配送/匿名配送に関するバリデーションルール
 */
class DeliveryAddressRule implements ValidationRule, DataAwareRule
{
    protected array $data = [];

    #[Override]
    public function setData(array $data):static
    {
        $this->data = $data;
        return $this;
    }

    #[Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $method = $this->data[SC::SHIPPING_METHOD];

        if (!$this->isAnonymousDelivery($method) && $this->isEmptyAddress()) {
            $fail("配送方法が{$value}の時は郵便番号、都道府県名、市町村名、住所1は必ず入力してください。");
        }

        if ($this->isAnonymousDelivery($method) && $this->isNotEmptyAddress()) {
            $fail("配送方法が{$value}の時は郵便番号、都道府県名、市町村名、住所1は入力しないでください。");
        }
    }

    /**
     * 配送方法が匿名配送かどうか検証する。
     *
     * @param string $method
     * @return boolean 匿名配送の場合はtrue、実名配送の場合はfalse
     */
    private function isAnonymousDelivery(string $method):bool {
        return $method == ShiptMethod::RAKURAKU->value || $method == ShiptMethod::DIRECT->value;
    }

    /**
     * 郵便番号、都道府県名、市町村名、住所1が全て未入力か検証する。
     *
     * @return boolean 1つでも空ならtrue, 全て空ではないならfalse
     */
    private function isEmptyAddress():bool
    {
        return empty($this->data[SC::STATE]) || empty($this->data[SC::CITY]) || empty($this->data[SC::ADDRESS_1]);
    }

    /**
     * 郵便番号、都道府県名、市町村名、住所1が全て入力済みか検証する。
     *
     * @return boolean 全て入力済みならtrue, 1つでも空ならfalse
     */
    private function isNotEmptyAddress():bool
    {
        $isNotEmpty = !empty($this->data[SC::STATE]) || !empty($this->data[SC::CITY]) || !empty($this->data[SC::ADDRESS_1]);
        return $isNotEmpty;
    }
}
