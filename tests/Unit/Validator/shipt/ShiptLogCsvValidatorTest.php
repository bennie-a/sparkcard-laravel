<?php

namespace Tests\Unit\Validator\shipt;

use App\Enum\ShiptMethod;
use App\Enum\ShopPlatform;
use App\Http\Validator\ShiptLogCsvValidator;
use App\Models\Stockpile;
use App\Services\Constant\GlobalConstant;
use App\Services\Constant\ErrorConstant as EC;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;
use Tests\Unit\DB\Shipt\ShiptLogTestHelper;
use App\Services\Constant\ShiptConstant as SC;
use App\Services\Constant\StockpileHeader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Util\TestDateUtil;

#[TestDox('注文情報解析機能でアップロードされるCSVデータのバリデーションテスト')]
#[CoversClass(ShiptLogCsvValidator::class)]
class ShiptLogCsvValidatorTest extends TestCase
{
    #[Test]
    #[TestDox('order行のバリデーションチェックOK')]
    #[DataProvider('okOrderProvider')]
    public function OkOrderInfo(string $key, string $value): void
    {
        $record = $this->createBuyerInfo();
        if ($key) {
            $record[$key] = $value;
        }

        $error = $this->validateOrderRow($record);
        $this->assertNull($error, 'バリデーションエラーの有無');
    }

    public static function okOrderProvider(): array
    {
        return [
            '全て入力済み' => ['', ''],
            '注文の商品金額合計が50' => [SC::ORDER_PRICE, '50'],
            '送料が0' => [SC::SHIPPING_PRICE, '0'],
            '送料がDBに存在する価格' => [SC::SHIPPING_PRICE, '85'],
            'クーポン割引額が0' => [SC::DISCOUNT_AMOUNT, '0'],
            'クーポン割引額が1以上' => [SC::DISCOUNT_AMOUNT, '1'],
            '購入者名が全角' => [SC::BUYER, 'あいうえお'],
            '購入者名が半角' => [SC::BUYER, 'abcde'],
        ];
    }

    #[Test]
    #[TestDox('注文番号チェック')]
    #[DataProvider('orderIdProvider')]
    public function ngOrderId(string $value, string $msg) {
        $this->verifyBuyerError(SC::ORDER_ID, $value, $msg);
    }

    public static function orderIdProvider(): array
    {
        return [
            '未入力' => ['', '注文番号は必ず入力してください。'],
            '全角文字列' => ['ａｂｃ１２３', '注文番号は半角英数字と記号を入力してください。'],
            '改行コード混在' => ["abc\n123", '注文番号は半角英数字と記号を入力してください。'],
        ];
    }

    #[Test]
    #[TestDox('購入者名チェック')]
    public function ngBuyerName() {
        $this->verifyBuyerError(SC::BUYER, '', '購入者名は必ず入力してください。');
    }


    #[Test]
    #[TestDox('注文の商品金額合計チェック')]
    #[DataProvider('orderPrice')]
    public function ngOrderPrice(string $value, string $msg) {
        $this->verifyBuyerError(SC::ORDER_PRICE, $value, $msg);
    }

    public static function orderPrice() {
        return self::numericProvider(SC::ORDER_PRICE, 50);
    }

    #[Test]
    #[TestDox('クーポン割引額チェック')]
    #[DataProvider('coupon')]
    public function ngCoupon(string $value, string $msg) {
        $this->verifyBuyerError(SC::DISCOUNT_AMOUNT, $value, $msg);
    }

    public static function coupon() {
        return self::numericProvider(SC::DISCOUNT_AMOUNT, 0);
    }

    #[Test]
    #[TestDox('送料チェック')]
    #[DataProvider('shippingPrice')]
    public function ngShippingPrice(string $value, string $msg) {
        $this->verifyBuyerError(SC::SHIPPING_PRICE, $value, $msg);
    }

    public static function shippingPrice() {
        $case =  self::numericProvider(SC::SHIPPING_PRICE, 0);
        $case['存在しない送料'] = ['9999', '送料がDBに存在しません。'];
        return $case;
    }

    #[Test]
    #[TestDox('商品情報行のバリデーションチェックOK')]
    #[DataProvider('productRowProvider')]
    public function okProductRow(string $key, string $value) {
        $record = $this->createProductInfo();
        if ($key) {
            $record[$key] = $value;
        }
        $error = $this->validateProductRow($record);
        $this->assertNull($error, 'バリデーションエラーの有無');
    }

    public static function productRowProvider(): array
    {
        return [
            '全て入力済み' => ['', ''],
            '商品名が全角' => [SC::PRODUCT_NAME, 'あいうえお'],
            '商品名が半角' => [SC::PRODUCT_NAME, 'abcde'],
            '出荷枚数が1以上の数字' => [SC::QUANTITY, '1'],
            '商品単価が50' => [SC::PRODUCT_PRICE, '50'],
            '住所2が未入力' => [SC::ADDRESS_2, ''],
            '市町村名が市名' => [SC::CITY, '○○市'],
            '市町村名が区名' => [SC::CITY, '○○区'],
            '市町村名が郡名' => [SC::CITY, '○○郡'],
            '市町村名が町名' => [SC::CITY, '○○町'],
            '市町村名が村名' => [SC::CITY, '○○村'],
        ];
    }

    #[Test]
    #[TestDox('住所OKパターン')]
    #[TestWith([ShiptMethod::TBD], '配送方法が未定+住所あり')]
    #[TestWith([ShiptMethod::NEKOPOST], '配送方法がネコポス+住所あり')]
    #[TestWith([ShiptMethod::YUPACKET], '配送方法がゆうパケットポストmini+住所あり')]
    #[TestWith([ShiptMethod::REGISTER_MAIL], '配送方法が簡易書留+住所あり')]
    #[TestWith([ShiptMethod::CLICK], '配送方法がクリックポスト+住所あり')]
    #[TestWith([ShiptMethod::RAKURAKU, true], '配送方法がらくらくメルカリ便+住所なし')]
    #[TestWith([ShiptMethod::DIRECT, true], '配送方法が手渡し+住所なし')]
    public function okAddressRow(ShiptMethod $method, bool $isAnonymous = false) {
        $record = $this->createProductInfo();
        $record[SC::SHIPPING_METHOD] = $method->value;
        if ($isAnonymous) {
            $record[SC::POSTAL_CODE] = '';
            $record[SC::STATE] = '';
            $record[SC::CITY] = '';
            $record[SC::ADDRESS_1] = '';
            $record[SC::ADDRESS_2] = '';
        }
        $error = $this->validateProductRow($record);
        $this->assertNull($error, 'バリデーションエラーの有無');
    }

    #[Test]
    #[TestDox('住所NGパターン')]
    #[TestWith([ShiptMethod::TBD], '配送方法が未定+住所なし')]
    #[TestWith([ShiptMethod::NEKOPOST], '配送方法がネコポス+住所なし')]
    #[TestWith([ShiptMethod::YUPACKET], '配送方法がゆうパケットポストmini+住所なし')]
    #[TestWith([ShiptMethod::REGISTER_MAIL], '配送方法が簡易書留+住所なし')]
    #[TestWith([ShiptMethod::CLICK], '配送方法がクリックポスト+住所なし')]
    #[TestWith([ShiptMethod::RAKURAKU, true], '配送方法がらくらくメルカリ便+住所あり')]
    #[TestWith([ShiptMethod::DIRECT, true], '配送方法が手渡し+住所あり')]
    public function ngAddressRow(ShiptMethod $method, bool $isAnonymous = true) {
        $record = $this->createProductInfo();
        $record[SC::SHIPPING_METHOD] = $method->value;
        if ($isAnonymous) {
            $record[SC::POSTAL_CODE] = '';
            $record[SC::STATE] = '';
            $record[SC::CITY] = '';
            $record[SC::ADDRESS_1] = '';
            $record[SC::ADDRESS_2] = '';
        }
        $error = $this->validateProductRow($record);
        $this->assertNull($error, 'バリデーションエラーの有無');
    }



    #[Test]
    #[TestDox('郵便番号チェック')]
    #[DataProvider('postalCodeProvider')]
    public function ngPostalCode(string $value, string $msg) {
        $this->verifyProductError(SC::POSTAL_CODE, $value, $msg);
    }

    public static function postalCodeProvider(): array
    {
        return [
            '郵便番号が文字列' => ['aa', '郵便番号は「123-4567」の形式で入力してください。'],
        ];
    }

    #[Test]
    #[TestDox('住所チェック')]
    #[DataProvider('addressProvider')]
    public function ngAddress(string $key, string $value, string $msg) {
        $this->verifyBuyerError($key, $value, $msg);
    }

    public static function addressProvider(): array
    {
        return [
            '都道府県が未入力' => [SC::STATE, '', '都道府県名は必ず入力してください。'],
            '都道府県が47都道府県以外' => [SC::STATE, 'アメリカ', '入力した都道府県名は不正です。'],
            '市区町村名が未入力' => [SC::CITY, '', '市区町村名は必ず入力してください。'],
            '市区町村名が市区町村以外の文字列' => [
                SC::CITY,
                'aaaa',
                '市区町村名は「市」「区」「町」「村」「郡」を最後につけてください。',
            ],
            'その他住所1が未入力' => [SC::ADDRESS_1, '', 'その他住所1は必ず入力してください。'],
        ];
    }

    /**
     * 数値チェックProvider
     *
     * @param string $key
     * @param integer $min
     * @return array
     */
    private static function numericProvider(string $key, int $min): array {
        $name = ShiptLogTestHelper::attribute($key);
        return [
            '未入力' => ['', "{$name}は必ず入力してください。"],
            '文字列' => ['1aaaa', "{$name}は半角数字を入力してください。"],
            '全角数字' => ['１２３', "{$name}は半角数字を入力してください。"],
            "{$min}未満" => [(string)($min - 1), "{$name}は{$min}以上の数字を入力してください。"],
        ];
    }

    // -------------------------------------- 以降旧バージョンテスト------------------------------------------------
    #[Test]
    #[TestDox('商品コードチェック')]
    #[DataProvider('productIdProvider')]
    public function ngProductId(string $value, string $msg) {
        $this->verifyItemError(GlobalConstant::ID, $value, $msg);
    }

    public static function productIdProvider(): array
    {
        return [
            '未入力' => ['', '商品コードは必ず入力してください。'],
            '文字列' => ['aaa', '商品コードは半角数字を入力してください。'],
            '全角数字' => ['１２３', '商品コードは半角数字を入力してください。'],
            '商品コードが0' => ['0', '商品コードは1以上の数字を入力してください。'],
            '存在しないID' => ['999999', '商品コードがDBに存在しません。'],
        ];
    }

    #[Test]
    #[TestDox('商品名チェック')]
    public function ngProductName() {
        $this->verifyItemError(SC::PRODUCT_NAME, '', '商品名は必ず入力してください。');
    }

    #[Test]
    #[TestDox('出荷枚数チェック')]
    #[DataProvider('quantityProvider')]
    public function ngQuantity(string $value, string $msg) {
        $this->verifyItemError(SC::QUANTITY, $value, $msg);
    }

    public static function quantityProvider(): array
    {
        return [
            '未入力' => ['', '出荷枚数は必ず入力してください。'],
            '文字列' => ['1aaaa', '出荷枚数は半角数字を入力してください。'],
            '全角数字' => ['１２３', '出荷枚数は半角数字を入力してください。'],
            '0' => ['0', '出荷枚数は1以上の数字を入力してください。'],
        ];
    }

    #[Test]
    #[TestDox('商品価格チェック')]
    #[DataProvider('productPriceProvider')]
    public function ngProductPrice(string $value, string $msg) {
        $this->verifyItemError(SC::PRODUCT_PRICE, $value, $msg);
    }

    public static function productPriceProvider(): array
    {
        return [
            '未入力' => ['', '商品価格は必ず入力してください。'],
            '文字列' => ['1aaaa', '商品価格は半角数字を入力してください。'],
            '全角数字' => ['１２３', '商品価格は半角数字を入力してください。'],
            '50未満' => ['49', '商品価格は50以上の数字を入力してください。'],
        ];
    }


    /**
     * 購入者情報に関するエラーを検証する。
     *
     * @param string $key
     * @param string $value
     * @param string $msg
     * @return void
     */
    private function verifyBuyerError(string $key, string $value, string $msg) {
        $record = $this->createBuyerInfo();
        $record[$key] = $value;
        $error = $this->validateOrderRow($record);
        $this->verifyError($error, $msg);
    }

    /**
     * 商品情報に関するエラーを検証する。
     *
     * @param string $key
     * @param string $value
     * @param string $msg
     * @return void
     */
    private function verifyProductError(string $key, string $value, string $msg) {
        $record = $this->createProductInfo();
        $record[$key] = $value;
        $error = $this->validateProductRow($record);
        $this->verifyError($error, $msg);
    }

    private function verifyAddressError(ShiptMethod $method, string $key, string $value, string $msg) {
        $record = $this->createProductInfo();
        $record[ShiptCon::SHIPPING_METHOD] = $method->value;
        $record[$key] = $value;
        $error = $this->validateProductRow($record);
        $this->verifyError($error, $msg);
    }

    /**
     * バリデーションエラーについて検証する。
     *
     * @param string $error
     * @param string $msg
     * @return void
     */
    public function verifyError(string $error, string $msg) {
        $this->assertNotNull($error, 'バリデーションエラーの有無');
        $this->assertEquals($msg, $error, 'バリデーションエラーメッセージ');
    }

    /**
     * バリデーションチェックを実行する。
     *
     * @param array $record
     * @return string|null
     */
    private function validateOrderRow(array $record):string|null {
        $validator = new ShiptLogCsvValidator();
        $error = $validator->validateOrderRow($record);
        return $error;
    }

    private function validateProductRow(array $record):string|null {
        $validator = new ShiptLogCsvValidator();
        $error = $validator->validateProductRows(collect([$record]));
        return $error->first();
    }
    /**
     * ランダムで注文情報を作成する。
     *
     * @return array
     */
    public function createBuyerInfo() {
        $orderPrice = fake()->numberBetween(50, 10000);
        $buyer = ShiptLogTestHelper::generateRandomBuyerInfo(ShopPlatform::MERCARI, $orderPrice);
        return $buyer;
    }

    /**
     * ランダムで商品情報行を作成する。
     *
     * @return array
     */
    private function createProductInfo() {
        $item = ShiptLogTestHelper::createItemInfo(false, false, 1);
        $item[SC::ORDER_ID] = ShiptLogTestHelper::generateOrderId(ShopPlatform::MERCARI);

        $item[SC::PRODUCT_ID] = $item[GlobalConstant::ID];
        return $item;
    }
}
