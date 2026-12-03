<?php
namespace App\Http\Validator;

use App\Exceptions\api\Csv\CsvInvalidRowException;
use App\Http\Validator\AbstractCsvValidator;
use App\Rules\Halfsize;
use App\Rules\PostalCodeRule;
use App\Rules\StateRule;
use App\Services\Constant\ShiptConstant as ShiptCon;
use App\Services\Constant\StockpileHeader as Header;
use Illuminate\Support\Facades\Validator;
use App\Services\Constant\ErrorConstant as EC;

/**
 * 注文CSVのバリデーションクラス
 */
class ShiptLogCsvValidator {
    /**
     * @see AbstractCsvValidator::validationRules
     */
   protected function validationRules():array {
    return [
        // ShiptCon::TYPE => ["required", "in:{MercariCsvType::ORDER->value}, {MercariCsvType::PRODUCT->value}"],
        // ShiptCon::ORDER_ID => ['required', new Halfsize()],
        // ShiptCon::BUYER => 'required',
        // ShiptCon::PRODUCT_ID => 'required|numeric|min:1|exists:stockpile,id',
        // ShiptCon::PRODUCT_NAME => 'required',
        // Header::QUANTITY => 'required|numeric|min:1',
        // ShiptCon::ORDER_PRICE => 'required|numeric|min:50',
        // ShiptCon::PRODUCT_PRICE => 'required|numeric|min:50',
        // ShiptCon::SHIPPING_PRICE => 'required|numeric|min:85',
        // ShiptCon::DISCOUNT_AMOUNT => 'required|numeric|min:0',
        // ShiptCon::POSTAL_CODE => ['required', PostalCodeRule::rules()],
        // ShiptCon::STATE => ['required', StateRule::rules()],
        // ShiptCon::CITY => 'required|string|regex:/[市区町村郡]/u',
        // ShiptCon::ADDRESS_1 => 'required|string'
    ];
   }

   /**
    * 顧客情報行のバリデーションチェックを行う。
    *
    * @param array $row
    * @return void
    * @throws CsvInvalidRowException
    */
    public function validateOrderRow(int $index, array $row):void
    {
        $messages = array_merge($this->orderMessages(), __('validation'));
        $validator = Validator::make($row, $this->orderRules(), $messages, $this->orderAttributes());
        if ($validator->fails()) {
            $errors[] = [EC::ROW => $index, EC::MSG  => $validator->errors()->first()];
            throw new CsvInvalidRowException($errors);
        }
    }

   /**
    * 顧客情報行のバリデーションルール
    *
    * @return array
    */
   public function orderRules():array {
        return [
            ShiptCon::TYPE => ["required", "in:order"],
            ShiptCon::ORDER_ID => ['required', new Halfsize()],
            ShiptCon::BUYER => 'required',
            ShiptCon::ORDER_PRICE => 'required|numeric|min:50',
            ShiptCon::SHIPPING_PRICE => 'required|numeric|min:85',
            ShiptCon::DISCOUNT_AMOUNT => 'required|numeric|min:0',
        ];
   }

   /**
    * 商品行のバリデーションルール
    *
    * @return array
    */
   public function productRules():array {
        return [
            ShiptCon::TYPE => ["required", "in: product"],
            ShiptCon::ORDER_ID => ['required', new Halfsize()],
            ShiptCon::PRODUCT_ID => 'required|numeric|min:1|exists:stockpile,id',
            ShiptCon::PRODUCT_NAME => 'required',
            Header::QUANTITY => 'required|numeric|min:1',
            ShiptCon::PRODUCT_PRICE => 'required|numeric|min:50',
            ShiptCon::POSTAL_CODE => [PostalCodeRule::rules()],
            ShiptCon::STATE => [StateRule::rules()],
            ShiptCon::CITY => 'string|regex:/[市区町村郡]/u',
        ];
   }

 /**
     *
     * @see AbstractCsvValidator::attributes
     * @return array
     */
   protected function attributes():array {
        return [
            ShiptCon::PRODUCT_PRICE => '商品価格',
            ShiptCon::SINGLE_PRICE => '単価',
            ShiptCon::TOTAL_PRICE => '支払い価格',
            ShiptCon::PRODUCT_ID => '商品コード',
            ShiptCon::PRODUCT_NAME =>'商品名',
            Header::QUANTITY => '出荷枚数',
            ShiptCon::DISCOUNT_AMOUNT => 'クーポン割引額'
        ];
    }

    /**
     * 各機能固有のメッセージを取得する。
     *
     * @return array
     */
    public function messages():array {
        return [
            'shipping_postal_code.regex' => '郵便番号は「123-4567」の形式で入力してください。',
            'shipping_city.regex' => '市区町村名は「市」「区」「町」「村」「郡」を最後につけてください。',
        ];
    }

    private function orderMessages():array {
        return [
            'type.in' => '注文情報の種類は「order」を入力してください。',
        ];
    }

    private function orderAttributes():array {
        return [
            ShiptCon::ORDER_PRICE => '注文の商品金額合計',
            ShiptCon::SHIPPING_PRICE => '送料',
            ShiptCon::DISCOUNT_AMOUNT => 'クーポン割引額'
        ];
    }

}
