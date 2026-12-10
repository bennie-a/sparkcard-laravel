<?php
namespace App\Http\Validator;


use App\Rules\Halfsize;
use App\Rules\Shipt\DeliveryAddressRule;
use App\Rules\Shipt\PostalCodeRule;
use App\Rules\StateRule;
use App\Services\Constant\ShiptConstant as ShiptCon;
use App\Services\Constant\StockpileHeader as Header;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * 注文CSVのバリデーションクラス
 */
class ShiptLogCsvValidator {

   /**
    * 顧客情報行のバリデーションチェックを行う。
    *
    * @param array $row
    * @return string|null
    */
    public function validateOrderRow(array $row):string|null
    {
        $messages = array_merge($this->orderMessages(), __('validation'));
        $validator = Validator::make($row, $this->orderRules(), $messages, $this->orderAttributes());
        if ($validator->fails()) {
            return $validator->errors()->first();
        }
        return null;
    }

   /**
    * 顧客情報行のバリデーションルール
    *
    * @return array
    */
   private function orderRules():array {
        return [
            ShiptCon::ORDER_ID => ['required', new Halfsize()],
            ShiptCon::BUYER => 'required',
            ShiptCon::ORDER_PRICE => 'required|numeric|min:50',
            ShiptCon::SHIPPING_PRICE => ['required', 'numeric', 'min:0', Rule::exists('shipping', 'price')->where('deleted', 'false')],
            ShiptCon::DISCOUNT_AMOUNT => 'required|numeric|min:0',
        ];
   }

   /**
    * 商品情報行のバリデーションチェックを行う。
    *
    * @param Collection $rows
    * @return Collection
    */
    public function validateProductRows(Collection $rows):Collection
    {
        $messages = array_merge($this->productMessages(), __('validation'));
        $errors = collect([]);
        $rows->each(function ($row, $index) use ($messages, &$errors) {
            $validator = Validator::make($row, $this->productRules(), $messages, $this->productAttributes());
            if ($validator->fails()) {
                $errors->put($index, $validator->errors()->first());
            }
        });
        return $errors;
    }

   /**
    * 商品行のバリデーションルール
    *
    * @return array
    */
   private function productRules():array {
        return [
            ShiptCon::ORDER_ID => ['required', new Halfsize()],
            ShiptCon::PRODUCT_ID => 'required|numeric|min:1|exists:stockpile,id',
            ShiptCon::PRODUCT_NAME => 'required',
            Header::QUANTITY => 'required|numeric|min:1',
            ShiptCon::PRODUCT_PRICE => 'required|numeric|min:50',
            ShiptCon::SHIPPING_METHOD => ['required', new DeliveryAddressRule()],
            ShiptCon::POSTAL_CODE => [PostalCodeRule::rules()],
            ShiptCon::STATE => [StateRule::rules()],
            ShiptCon::CITY => ['string','regex:/[市区町村郡]/u'],
        ];
   }

    /**
     * 商品情報固有のメッセージを取得する。
     *
     * @return array
     */
    public function productMessages():array {
        return [
            'type.in' => 'typeには「product」を入力してください。',
            'shipping_postal_code.regex' => '郵便番号は「123-4567」の形式で入力してください。',
            'shipping_city.regex' => '市区町村名は「市」「区」「町」「村」「郡」を最後につけてください。',
        ];
    }

    private function orderMessages():array {
        return [
            'type.in' => 'typeには「order」を入力してください。',
        ];
    }

    private function orderAttributes():array {
        return [
            ShiptCon::ORDER_PRICE => 'order_price',
            ShiptCon::SHIPPING_PRICE => '送料',
            ShiptCon::DISCOUNT_AMOUNT => 'クーポン割引額'
        ];
    }

    private function productAttributes():array {
        return [
            ShiptCon::PRODUCT_PRICE => 'product_price',
            ShiptCon::PRODUCT_ID => '在庫ID',
            ShiptCon::PRODUCT_NAME =>'商品名',
            Header::QUANTITY => '出荷枚数',
        ];
    }
}
