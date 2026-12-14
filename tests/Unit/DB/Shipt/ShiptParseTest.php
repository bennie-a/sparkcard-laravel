<?php

namespace Tests\Unit\DB\Shipt;

use App\Enum\Shipt\MercariCsvType;
use App\Enum\ShiptMethod;
use App\Enum\ShopPlatform;
use App\Http\Controllers\ShiptLogController;
use App\Http\Response\CustomResponse;
use App\Libs\MtgJsonUtil;
use App\Models\Shipping;
use App\Models\Shipt\Orders;
use App\Models\Stockpile;
use App\Repositories\Api\Shipt\ShiptMethodRepository;
use App\Services\CardBoardService;
use App\Services\Constant\CardConstant as CC;
use App\Services\Constant\GlobalConstant as GC;
use App\Services\Constant\ShiptConstant as SC;
use App\Services\Constant\ErrorConstant as EC;
use App\Services\Constant\StockpileHeader as SH;
use App\Services\Constant\StockpileHeader;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Unit\DB\Shipt\ShiptLogTestHelper;
use Tests\Database\Seeders\DatabaseSeeder;
use Tests\Database\Seeders\Shipt\TestOrderSeeder;
use Tests\Database\Seeders\TestCardInfoSeeder;
use Tests\Database\Seeders\TestStockpileSeeder;
use Tests\Database\Seeders\TruncateAllTables;
use Tests\TestCase;
use Tests\Trait\ApiErrorAssertions;
use Tests\Util\TestDateUtil;

/**
 * 出荷情報解析機能のテストケース
 */
#[CoversClass(ShiptLogController::class)]
#[TestDox('注文情報解析機能のテスト')]
class ShiptParseTest extends TestCase
{
    use ApiErrorAssertions;

    public function setup():void {
        parent::setup();
        $this->seed(TruncateAllTables::class);
        $this->seed(DatabaseSeeder::class);
        $this->seed(TestCardInfoSeeder::class);
        $this->seed(TestStockpileSeeder::class);
     }

     #[Test]
     #[TestDox('プラットフォームが正しく設定されているか確認する')]
     #[TestWith([ShopPlatform::MERCARI], 'メルカリ')]
     #[TestWith([ShopPlatform::BASE], 'BASE')]
     #[TestWith([ShopPlatform::DIRECT], '手渡し')]
     public function platform(ShopPlatform $platform): void {
        $buyerInfo = ShiptLogTestHelper::createBuyerInfo(1, false, false, 1, $platform);
         $response = $this->uploadOk([$buyerInfo]);
         $response->assertJsonPath('0.'.SC::PLATFORM, $platform->value);
     }

    #[TestDox('購入者情報が正しく集計されているか確認する')]
    #[TestWith([1, 1], '購入者1人_出荷商品1件')]
    #[TestWith([1, 2], '購入者1人_出荷商品2件')]
    #[TestWith([2, 1], '購入者2人_出荷商品1件')]
    #[TestWith([2, 1], '購入者2人_出荷商品2件')]
    public function testBuyerAndItemCount(int $buyerCount, int $itemCount): void
    {
        $today = TestDateUtil::formatToday();
        $buyerInfos = [];
        for ($i=0; $i < $buyerCount; $i++) {
            $buyerInfos[] = ShiptLogTestHelper::createBuyerInfo($itemCount, $today);
        }
        $this->assertEquals($itemCount, count($buyerInfos[0][SC::ITEMS]), '期待値側の商品数');
        $response = $this->uploadOk($buyerInfos);

        // 購入者数確認
        $response->assertJsonCount($buyerCount);
        for($i = 0; $i < $buyerCount; $i++) {
            $buyer = $buyerInfos[$i];
            $item = $buyer[SC::ITEMS][0];
            $exAddress = $item[SC::STATE].$item[SC::CITY].$item[SC::ADDRESS_1].' '.$item[SC::ADDRESS_2];
            $exPostalCode = $item[SC::POSTAL_CODE];

            // 購入者情報の確認
            $response->assertJson(function(AssertableJson $json) use($i, $buyer, $exAddress, $exPostalCode) {
                $json->whereAll([
                    "{$i}.". SC::PLATFORM => ShopPlatform::MERCARI->value,
                    "{$i}.". SC::PLATFORM_ORDER_ID => $buyer[SC::ORDER_ID],
                    "{$i}.". SC::BUYER => $buyer[SC::BUYER],
                    "{$i}.". SC::ZIPCODE => $exPostalCode,
                    "{$i}.". SC::ADDRESS => $exAddress,
                    "{$i}.". SC::ITEM_COUNT => count($buyer[SC::ITEMS]),
                    ]);
                $json->missingAll([GC::ID, SC::SHIPT_DATE, SC::PREV_ID, SC::NEXT_ID])->etc();
            });
        }
    }

    #[Test]
    #[TestDox('配送方法が実名配送の場合、郵便番号と住所が表記される')]
    #[DataProvider('stdDeliveryProvider')]
    public function okAddressByStdDelivery(ShopPlatform $platform, ShiptMethod $method) {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos($platform);
        $repo = new ShiptMethodRepository();
        $fee = $repo->findByMethod($method);

        $buyerInfo[SC::SHIPPING_PRICE] = $fee->price;
        $response = $this->uploadOk([$buyerInfo]);
        $item = $buyerInfo[SC::ITEMS][0];
        $exAddress = $item[SC::STATE].$item[SC::CITY].$item[SC::ADDRESS_1].' '.$item[SC::ADDRESS_2];
        $response->assertJsonPath('0.'.SC::ZIPCODE, $item[SC::POSTAL_CODE]);
        $response->assertJsonPath('0.'.SC::ADDRESS, $exAddress);
    }

    public static function stdDeliveryProvider()
    {
        $testcases = [];
        foreach(ShiptMethod::cases() as $method) {
            if ($method == ShiptMethod::TBD || $method == ShiptMethod::UNDEFINED || $method->isAnonymous()) {
                continue;
            }
            $testcases[$method->value] = [ShopPlatform::MERCARI, $method];
        }
        return $testcases;
    }

    #[Test]
    #[TestDox('配送方法が匿名配送の場合、郵便番号と住所に固定文字列が表記される')]
    #[TestWith([ShopPlatform::MERCARI, ShiptMethod::RAKURAKU, '匿名配送'], 'らくらくメルカリ便')]
    #[TestWith([ShopPlatform::DIRECT, ShiptMethod::DIRECT, '直接取引'], '手渡し')]
    public function okAddressByAnonDelivery(ShopPlatform $platform, ShiptMethod $method, string $address) {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos($platform);
        $repo = new ShiptMethodRepository();
        $fee = $repo->findByMethod($method);

        $buyerInfo[SC::SHIPPING_PRICE] = $fee->price;
        $response = $this->uploadOk([$buyerInfo]);
        $response->assertJsonPath('0.'.SC::ZIPCODE, '000-0000');
        $response->assertJsonPath('0.'.SC::ADDRESS, $address);
    }

    #[Test]
    #[TestDox('商品が単品の場合、枚数が正しく設定されているか確認する')]
    #[TestWith([false, 1], '送料別_通常版1枚')]
    #[TestWith([false, 2], '送料別_通常版複数枚')]
    #[TestWith([true, 1], '送料別_特別版1枚')]
    #[TestWith([true, 2], '送料別_特別版複数枚')]
    #[TestWith([false, 1, true], '送料込み_通常版1枚')]
    #[TestWith([false, 2, true], '送料込み_通常版複数枚')]
    #[TestWith([true, 1, true], '送料込み_特別版1枚')]
    #[TestWith([true, 2, true], '送料込み_特別版複数枚')]
    public function quantitySingle(bool $isPromo, int $quantity, bool $isFree = false): void {
        $buyerInfos = ShiptLogTestHelper::createBuyerInfo(1, false, $isPromo, $quantity);
        $feePerItems = 0;
        if (!$isFree) {
            // 送料別
            $buyerInfos[SC::SHIPPING_PRICE] = 85;
        } else {
            //送料無料
            $buyerInfos[SC::ITEMS][0][SC::PRODUCT_PRICE] = 300;
            $buyerInfos[SC::ORDER_PRICE] = $buyerInfos[SC::ITEMS][0][SC::PRODUCT_PRICE] * $buyerInfos[SC::ITEMS][0][SC::QUANTITY];
            $feePerItems = 85;
        }
        $response = $this->uploadOk([$buyerInfos]);
        $items = $buyerInfos[SC::ITEMS];
        $this->verifyItems($items, $response, $feePerItems);
    }

    #[Test]
    #[TestDox('商品がセット販売の場合、枚数が正しく設定されているか確認する')]
    #[TestWith([false, false, 1], '送料別_通常版1セット[Non-Foil]')]
    #[TestWith([true, false, 1], '送料別_通常版1セット[Foil]')]
    #[TestWith([false, true, 1], '送料別_特別版1セット[Non-Foil]]')]
    #[TestWith([true, true, 1], '送料別_特別版1セット[Foil]]')]
    #[TestWith([false, false, 2], '送料別_通常版2セット[Non-Foil]')]
    #[TestWith([true, false, 2], '送料別_通常版2セット[Foil]')]
    #[TestWith([false, true, 2], '送料別_特別版2セット[Non-Foil]]')]
    #[TestWith([true, true, 2], '送料別_特別版2セット[Foil]]')]
    #[TestWith([false, false, 1, true], '送料込み_通常版1セット[Non-Foil]')]
    #[TestWith([true, false, 1, true], '送料込み_通常版1セット[Foil]')]
    #[TestWith([false, true, 1, true], '送料込み_特別版1セット[Non-Foil]]')]
    #[TestWith([true, true, 1, true], '送料込み_特別版1セット[Foil]]')]
    #[TestWith([false, false, 2, true], '送料込み_通常版2セット[Non-Foil]')]
    #[TestWith([true, false, 2, true], '送料込み_通常版2セット[Foil]')]
    #[TestWith([false, true, 2, true], '送料込み_特別版2セット[Non-Foil]]')]
    #[TestWith([true, true, 2, true], '送料込み_特別版2セット[Foil]]')]
    public function quantitySetItems(bool $isFoil, bool $isPromo, int $quantity, bool $isFree = false): void {
        $shipment = 2;
        $buyerInfos = ShiptLogTestHelper::createBuyerInfo(2, $isFoil, $isPromo, $shipment*$quantity);
        $buyerInfos[SC::ITEMS] = array_map(function($item) use ($shipment, $quantity, $isFree) {
            $stock = Stockpile::find((int)$item[GC::ID]);
            // セット販売の商品名に変更
            $item[SC::PRODUCT_NAME] = ShiptLogTestHelper::product_name($stock, true, $shipment);
            logger()->info($item[SC::PRODUCT_NAME]);
            $item[SH::QUANTITY] = $quantity;
            if ($isFree) {
                $item[SC::PRODUCT_PRICE] =  fake()->numberBetween(300, 500);
            }

            $item[SC::SUBTOTAL] = $item[SC::PRODUCT_PRICE] * $quantity;
            return $item;
        }, $buyerInfos[SC::ITEMS]);
        $buyerInfos[SC::ORDER_PRICE] = collect($buyerInfos[SC::ITEMS])->sum(SC::SUBTOTAL);

        $feePerItems = 0;
        if (!$isFree) {
            // 送料別
            $buyerInfos[SC::SHIPPING_PRICE] = 85;
        } else {
            //送料無料
            $feePerItems = (int)round(85 / 2);
        }

        $response = $this->uploadOk([$buyerInfos]);
        $items = $buyerInfos[SC::ITEMS];
        $this->verifyItems($items, $response, $feePerItems, $shipment);
    }

    /**
     * 商品情報について検証する。
     *
     * @param array $exItems
     * @param TestResponse $response
     * @return void
     */
    private function verifyItems(array $exItems, TestResponse $response, int $FeePerItems, int $pcsPerSet = 1): void {
        foreach ($exItems as $i => $item) {
            $base = "0.".SC::ITEMS.".{$i}.";
            $response->assertJsonPath($base.SC::SHIPMENT, $this->shipment($item));
            $response->assertJsonPath($base.SC::STOCK.'.'.GC::ID, $item[GC::ID]);
            // 商品別の小計と単価を確認する。
            $quantity = $item[SC::QUANTITY];
            $productPrice = $item[SC::PRODUCT_PRICE] - $FeePerItems;
            $response->assertJsonPath($base.SC::SUBTOTAL, $productPrice * $quantity);
            $response->assertJsonPath($base.SC::UNIT_PRICE, (int)round($productPrice / $pcsPerSet));
        }
    }

    #[TestDox('出荷枚数が在庫枚数より少ないか同等なら出荷情報が返ってくるか確認する')]
    #[TestWith(['<'], '出荷枚数 < 在庫枚数')]
    #[TestWith(['='], '出荷枚数 = 在庫枚数')]
    public function testOkShipment(string $symbol) {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos();
        if ($symbol == '=') {
            $item = $buyerInfo[SC::ITEMS][0];
            $productId = $item[GC::ID];
            $stock = Stockpile::find((int)$productId);
            $item[SC::SHIPMENT] = $stock->quantity;
        }
        $this->uploadOk([$buyerInfo]);
    }

    /**
     * 出荷枚数を取得する。
     *
     * @return int
     */
    public function shipment(array $item):int {
        $product_name = $item[SC::PRODUCT_NAME];
        if (preg_match('/(\d+)枚\s*セット/u', $product_name, $matches)) {
            return  (int) $matches[1] * (int)$item[SC::QUANTITY];
        }
        return (int)$item[SC::QUANTITY];
    }

    #[Test]
    #[TestDox('送料別の場合、送料情報が正しく設定されているか確認する。')]
    #[TestWith([ShopPlatform::MERCARI, ShiptMethod::MINI], 'ショップがメルカリでミニレター')]
    #[TestWith([ShopPlatform::BASE, ShiptMethod::MINI], 'ショップがBASEでミニレター')]
    #[TestWith([ShopPlatform::MERCARI, ShiptMethod::REGISTER_MAIL], 'ショップがメルカリで簡易書留')]
    #[TestWith([ShopPlatform::BASE, ShiptMethod::REGISTER_MAIL], 'ショップがBASEで簡易書留')]
    #[TestWith([ShopPlatform::MERCARI, ShiptMethod::NEKOPOST], 'ショップがメルカリでネコポス')]
    #[TestWith([ShopPlatform::MERCARI, ShiptMethod::RAKURAKU], 'らくらくメルカリ便')]
    #[TestWith([ShopPlatform::BASE, ShiptMethod::YUPACKET], 'ゆうパケットポストmini')]
    public function testFeeExcluded(ShopPlatform $shop, ShiptMethod $method) {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos($shop);
        $exFee = Shipping::findByMethod($method->value);
        if ($method == ShiptMethod::NEKOPOST || $method == ShiptMethod::RAKURAKU) {
            $buyerInfo[SC::ITEMS][0][SC::SHIPPING_METHOD] = $method->value;
        }
        if ( $method == ShiptMethod::RAKURAKU) {
            $buyerInfo[SC::ITEMS][0][SC::POSTAL_CODE] = '';
            $buyerInfo[SC::ITEMS][0][SC::STATE] = '';
            $buyerInfo[SC::ITEMS][0][SC::CITY] = '';
            $buyerInfo[SC::ITEMS][0][SC::ADDRESS_1] = '';
            $buyerInfo[SC::ITEMS][0][SC::ADDRESS_2] = '';
        }
        $buyerInfo[SC::SHIPPING_PRICE] = $exFee->price;

        $response = $this->uploadOk([$buyerInfo]);
        $exsubtotal = $buyerInfo[SC::ORDER_PRICE] + $exFee->price;
        $this->verifyFeeInfo($response, $exFee, $exsubtotal);
        // 商品別の小計と単価は送料が按分されていないことを確認する。
        $response->assertJsonPath('0.'.SC::ITEMS.'.0.'.SC::SUBTOTAL, $buyerInfo[SC::ITEMS][0][SC::SUBTOTAL]);
        $response->assertJsonPath('0.'.SC::ITEMS.'.0.'.SC::UNIT_PRICE, $buyerInfo[SC::ITEMS][0][SC::PRODUCT_PRICE]);
    }

    #[TestDox('送料込みの場合、価格に見合った送料が正しく設定されているか、
                        小計と単価が送料分按分されているか確認する')]
    #[TestWith([1499, ShiptMethod::MINI, ShopPlatform::MERCARI], 'メルカリ経由1500円未満⇒ミニレター')]
    #[TestWith([1500, ShiptMethod::NEKOPOST, ShopPlatform::MERCARI], 'メルカリ経由1500円⇒ネコポス')]
    #[TestWith([9999, ShiptMethod::NEKOPOST, ShopPlatform::MERCARI], 'メルカリ経由9999円⇒ネコポス')]
    #[TestWith([10000, ShiptMethod::REGISTER_MAIL, ShopPlatform::MERCARI], 'メルカリ経由10000円以上⇒簡易書留')]
    #[TestWith([4999, ShiptMethod::MINI, ShopPlatform::BASE], 'BASE経由4999円未満⇒ミニレター')]
    #[TestWith([5000, ShiptMethod::YUPACKET, ShopPlatform::BASE], 'BASE経由1500円⇒ゆうパケットポストmini')]
    #[TestWith([9999, ShiptMethod::YUPACKET, ShopPlatform::BASE], 'BASE経由9999円⇒ゆうパケットポストmini')]
    #[TestWith([10000, ShiptMethod::REGISTER_MAIL, ShopPlatform::BASE], 'BASE経由10000円以上⇒簡易書留')]
    public function testFeeIncludedFromMercari(int $productPrice, ShiptMethod $method, ShopPlatform $shop) {
        $buyerInfo = ShiptLogTestHelper::createBuyerInfo(2, false, false, 4, $shop);
        $buyerInfo[SC::ITEMS] = array_map(function($item) {
                $stock = Stockpile::find((int)$item[GC::ID]);
                // セット販売の商品名に変更
                $item[SC::PRODUCT_NAME] = ShiptLogTestHelper::product_name($stock, true, $item[SC::QUANTITY]);

                logger()->info($item[SC::PRODUCT_NAME]);
                $item[SH::QUANTITY] = 1;
                return $item;
                }, $buyerInfo[SC::ITEMS]);
        $buyerInfo[SC::ORDER_PRICE] = $productPrice;

        $splitPrice = ShiptLogTestHelper::splitNumberRandomly($productPrice, 2, 300);
        for ($i = 0; $i < count($buyerInfo[SC::ITEMS]); $i++) {
            $buyerInfo[SC::ITEMS][$i][SC::PRODUCT_PRICE] = $splitPrice[$i];
            if ($method == ShiptMethod::NEKOPOST) {
                $buyerInfo[SC::ITEMS][$i][SC::SHIPPING_METHOD] = $method->value;
            }
        }
        $this->assertEquals(0, $buyerInfo[SC::SHIPPING_PRICE], '送料無料');
        $response = $this->uploadOk([$buyerInfo]);

        $exFee = Shipping::findByMethod($method->value);
        $this->verifyFeeInfo($response, $exFee, $productPrice);
        $exAllocated =  (int)round($exFee->price / 2);
        for ($i = 0; $i < count($buyerInfo[SC::ITEMS]); $i++) {
            $basePath = "0.".SC::ITEMS.".{$i}.";
            $exSubtotal = $splitPrice[$i] - $exAllocated;
            $response->assertJsonPath($basePath.SC::SUBTOTAL, $exSubtotal);
            $shipment = $this->shipment($buyerInfo[SC::ITEMS][$i]);
            $response->assertJsonPath($basePath.SC::UNIT_PRICE, (int)round($exSubtotal / $shipment));
        }
    }

    /**
     * 合計金額、最終請求金額、送料情報について検証する。
     *
     * @param TestResponse $response
     * @param Shipping $exFee
     * @param integer $exsubtotal
     * @return void
     */
    private function verifyFeeInfo(TestResponse $response, Shipping $exFee, int $exsubtotal) {
        $response->assertJsonPath('0.'.SC::ITEM_SUBTOTAL, $exsubtotal);
        $response->assertJsonPath('0.'.SC::GRAND_TOTAL, $exsubtotal);
        $response->assertJsonPath('0.'.SC::FEE.'.'.GC::ID, $exFee->id);
        $response->assertJsonPath('0.'.SC::FEE.'.'.SC::METHOD, $exFee->name);
        $response->assertJsonPath('0.'.SC::FEE.'.'.SC::PRICE, $exFee->price);
    }

    #[TestDox('クーポン割引合計額と最終請求金額が正しく計算されているか確認する')]
    #[TestWith([0], '割引なし')]
    #[TestWith([100], '割引あり')]
    public function testTotalPriceCalc(int $discount): void {
        $buyerInfo = ShiptLogTestHelper::createBuyerInfo(1, false, false, 1);
        $buyerInfo[SC::DISCOUNT_AMOUNT] = $discount;
        $response = $this->uploadOk([$buyerInfo]);

        $response->assertJson(function(AssertableJson $json) use ($buyerInfo, $discount){
            $json->hasAll([
                '0.'.SC::ITEM_SUBTOTAL,
                '0.'.SC::DISCOUNT_AMOUNT,
                '0.'.SC::GRAND_TOTAL
                ])->etc();

            $exSubtotal = $this->calcExSubtotal($buyerInfo);
            $json->whereAll([
                '0.'.SC::PLATFORM_ORDER_ID => $buyerInfo[SC::ORDER_ID],
                '0.'.SC::ITEM_SUBTOTAL => $exSubtotal,
                '0.'.SC::DISCOUNT_AMOUNT => $discount,
                '0.'.SC::GRAND_TOTAL => $exSubtotal - $discount
            ])->etc();
        });
    }

    #[TestDox('在庫情報が正しく表示されているか確認する')]
    #[TestWith([false, false], '通常版NonFoil')]
    #[TestWith([true, false], '通常版Foil')]
    #[TestWith([false, true], '特別版NonFoil')]
    #[TestWith([true, true], '特別版Foil')]
    public function testStock(bool $isFoil = false, bool $isPromo = false): void {
        $buyerInfos = ShiptLogTestHelper::createBuyerInfo(1, $isFoil, $isPromo);
        $response = $this->uploadOk([$buyerInfos]);
        $items = $buyerInfos[SC::ITEMS];
        foreach ($items as $i => $item) {
            $stock = Stockpile::find((int)$item[GC::ID]);
            $card = $stock->cardinfo;
            $exp = $card->expansion;
            $foil = $card->foiltype;
            $promo = $card->promotype;

            $response->assertJson(function(AssertableJson $json) use($i, $stock, $card, $exp, $foil, $promo) {
                // 共通ベースパス
                $base = "0." . SC::ITEMS . ".{$i}." . SC::STOCK;
                $expected = [
                    $base.".".GC::ID => $stock->id,
                    $base.".".CC::CARD.".".GC::NAME => $card->name,
                    $base.".".CC::CARD.".".CC::NUMBER => $card->number,
                    $base.".".CC::CARD.".".CC::COLOR => $card->color_id,
                    $base.".".CC::CARD.".".CC::IMAGE_URL => $card->image_url,
                    $base.".".CC::CARD.".".CC::EXP.".".GC::NAME => $exp->name,
                    $base.".".CC::CARD.".".CC::EXP.".".CC::ATTR => $exp->attr,
                    $base.".".CC::CARD.".".CC::FOIL.".".GC::ID => $foil->id,
                    $base.".".CC::CARD.".".CC::FOIL.".".GC::NAME => $foil->name,
                    $base.".".CC::CARD.".".CC::PROMOTYPE.".".GC::ID => $promo->id,
                    $base.".".CC::CARD.".".CC::PROMOTYPE.".".GC::NAME => $promo->name,
                    $base.".".SH::LANG => $stock->language,
                    $base.".".SH::CONDITION => $stock->condition,
                    $base.".".SH::QUANTITY => $stock->quantity,
                ];

                $json->whereAll($expected);
            });
        }
    }

    #[TestDox('isRegisteredフラグが正しく設定されているか確認する')]
    #[TestWith([false], '未登録')]
    #[TestWith([true], '登録済み')]
    public function testIsRegistered(bool $isRegistered) {
        $buyerInfos = [ShiptLogTestHelper::createTodayOrderInfos()];
        if ($isRegistered) {
            $this->seed(TestOrderSeeder::class);
            $order = Orders::inRandomOrder()->first();
            $buyerInfos[0][SC::ORDER_ID] = $order->platform_order_id;
            $buyerInfos[0][SC::BUYER] = $order->buyer_name;

            $orderitem = $order->orderitems->first();
            $buyerInfos[0][SC::ITEMS][0][GC::ID] = $orderitem->stock_id;
            $buyerInfos[0][SC::ITEMS][0][ SH::QUANTITY] = $orderitem->quantity;
        }

        $response = $this->uploadOk($buyerInfos);
        $response->assertJsonPath('0.'.SC::ITEMS.'.0.'.SC::IS_REGISTERED, $isRegistered);
    }

    /**
     * アップロードOKパターン
     *
     * @param array $buyerInfos
     * @return TestResponse $response
     */
    private function uploadOk(array $buyerInfos) {
        $orderIds = array_map(function($info) {return $info[SC::ORDER_ID];}, $buyerInfos);
        $this->setMockCardBoard($orderIds);

        $implode = $this->createCsvLine($buyerInfos);
        $content = ShiptLogTestHelper::createCsvContent($implode);
        $response = $this->upload($content);
        $response->assertJsonStructure([
            '*' => [
                SC::PLATFORM,
                SC::PLATFORM_ORDER_ID,
                SC::BUYER,
                SC::ZIPCODE,
                SC::ADDRESS,
                SC::ITEM_SUBTOTAL,
                SC::ITEM_COUNT,
                SC::DISCOUNT_AMOUNT,
                SC::FEE,
                SC::ITEMS => [
                    '*' => [
                        SC::STOCK => [
                            GC::ID,
                            CC::CARD => [
                                GC::NAME,
                                CC::EXP => [
                                    GC::NAME,
                                    CC::ATTR
                                ],
                                CC::NUMBER,
                                CC::IMAGE_URL,
                                CC::COLOR,
                                CC::FOIL => [
                                    GC::ID,
                                    GC::NAME
                                ],
                                CC::PROMOTYPE => [
                                    GC::ID,
                                    GC::NAME
                                ]
                            ],
                            SH::CONDITION,
                            SH::LANG,
                            SH::QUANTITY
                        ],
                        SC::STOCK,
                        SC::SHIPMENT,
                        SC::SUBTOTAL,
                        SC::UNIT_PRICE,
                        SC::IS_REGISTERED
                        ]
                    ]
                ]
            ]);

            $response->assertJsonMissingPath('*.'.'shipping_date');

            return $response;
    }

    /**
     * CardBoardServiceのMockを設定する。
     *
     * @param array $orderIds
     * @return void
     */
    private function setMockCardBoard(array $orderIds) {
        $mock = \Mockery::mock(CardBoardService::class);
        $errorId = 'error';
        foreach($orderIds as $id) {
            if ($id === $errorId) {
                continue;
            }
            $mock->shouldReceive('findByOrderId')
                    ->with($id)
                    ->andReturn(collect([
                        (object)[
                            'id' => 123,
                            'title' => 'テストカード'
                        ]
             ]));
        }
        $mock->shouldReceive('findByOrderId')
        ->with($errorId)
        ->andReturn(collect([]));

        $this->app->instance(\App\Services\CardBoardService::class, $mock);
    }

    #[TestDox('ファイルエラー: ヘッダー不足')]
    #[Group('file-error')]
    public function testNgLackOfHeader(): void {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos();
        $header  = ShiptLogTestHelper::getHeader();
        // shipping_dateヘッダーを削除
        $header = str_replace(SC::PRODUCT_ID, '', $header);
        $implode = $this->createCsvLine([$buyerInfo]);
        $content = <<<CSV
        {$header}
        {$implode}
        CSV;
        $this->verifyFileError($content, 'lack-of-header', SC::PRODUCT_ID);
    }

    #[TestDox('ファイルエラー: ヘッダーがない')]
    #[Group('file-error')]
    public function testNgNoHeader() : void {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos();
        $implode = $this->createCsvLine([$buyerInfo]);
        $content = <<<CSV
        {$implode}
        CSV;
        $this->verifyFileError($content, 'no-header');
    }

    #[TestDox('ファイルエラー: データ行がない')]
    #[Group('file-error')]
    public function testNgEmptyData(): void {
        $content = ShiptLogTestHelper::createCsvContent('');
        $this->verifyFileError($content, 'empty-content');
    }

    #[TestDox('ファイルエラー: 空ファイル')]
    #[Group('file-error')]
    public function testNgEmptyFile(): void {
        $expJson = [
            EC::TITLE => 'Validation Error',
            EC::DETAIL => 'ファイルが空です',
        ];
        $this->uploadNg('', Response::HTTP_BAD_REQUEST, $expJson);
    }

    #[TestDox('ファイルエラー: CSV形式以外のファイルをアップロード')]
    #[Group('file-error')]
    public function testNgPngFile(): void {
        $image = UploadedFile::fake()->create('test_image.png', 100, 'image/png');
        $response = $this->uploadFile($image, Response::HTTP_BAD_REQUEST);
        $this->assertJsonError($response, Response::HTTP_BAD_REQUEST, [
            EC::TITLE => 'Validation Error',
            EC::DETAIL => 'ファイルはCSV形式でアップロードしてください']);
    }

    #[TestDox('不正な商品情報がある場合、行数とメッセージが返ってくるか検証する。')]
    #[TestWith([MercariCsvType::ORDER, SC::ORDER_ID, 'error', 'no-notion', 2], '注文番号が入力されたNotionカードが存在しない')]
    #[TestWith([MercariCsvType::PRODUCT, SC::QUANTITY, '999', 'excess-shipment'], '出荷枚数が在庫枚数より多い')]
    #[TestWith([MercariCsvType::PRODUCT, GC::ID, '3', 'zero_quantity'], '在庫枚数が無い')]
    public function testNgItemError(MercariCsvType $type, string $key, string $value, string $msg, int $row = 3): void {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos();
        if ($type == MercariCsvType::ORDER) {
            $buyerInfo[$key] =$value;
        } else {
            $buyerInfo[SC::ITEMS][0][$key] = $value;
        }

        $implode = $this->createCsvLine([$buyerInfo]);
        $base = 'validation.items';
        $this->setMockCardBoard([$buyerInfo[SC::ORDER_ID]]);
        $status = CustomResponse::HTTP_CSV_VALIDATION;

        $response = $this->uploadNgContent($implode, $status);
        $this->assertRowError($response,  __("$base.$msg.detail"), $row);
    }

    #[TestDox('バリデーションエラーが発生した時のエラー情報を検証する。')]
    #[TestWith([MercariCsvType::ORDER, '注文の商品金額合計は半角数字を入力してください。', 2], 'order行に異常値がある')]
    #[TestWith([MercariCsvType::PRODUCT, '商品単価は半角数字を入力してください。', 3], 'product行に異常値がある')]
    public function testNgValidator(MercariCsvType $type, string $msg, int $number): void
    {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos();
        if ($type == MercariCsvType::PRODUCT) {
            $buyerInfo[SC::ITEMS][0][SC::PRODUCT_PRICE] = 'aaa';
        } else {
            $buyerInfo[SC::ORDER_PRICE] = 'aaa';
        }

        $implode = $this->createCsvLine([$buyerInfo]);

        $this->setMockCardBoard([$buyerInfo[SC::ORDER_ID]]);
        $status = CustomResponse::HTTP_CSV_VALIDATION;
        $response = $this->uploadNgContent($implode, $status);
        $this->assertRowError($response, $msg, $number);
    }

    #[Test]
    #[TestDox('注文情報が不足している場合のエラー情報を検証する。')]
    #[TestWith([MercariCsvType::ORDER, 'order行不足'], 'order行が無い')]
    #[TestWith([MercariCsvType::PRODUCT, 'product行不足'], 'product行が無い')]
    public function ngLackShiptInfo(MercariCsvType $type, string $title): void
    {
        $buyerInfo = ShiptLogTestHelper::createTodayOrderInfos();
        $implode = '';
        $msg = '';
        if ($type == MercariCsvType::PRODUCT) {
            unset($buyerInfo[SC::ITEMS]);
            $implode = $this->createCsvLine([$buyerInfo]);
            $msg = "product行がありません。({$buyerInfo[SC::ORDER_ID]})";
        } else {
            $implode = $this->createCsvItemLine($buyerInfo[SC::ORDER_ID], $buyerInfo[SC::ITEMS]);
            $msg = "order行がありません。({$buyerInfo[SC::ORDER_ID]})";
        }

        $content = ShiptLogTestHelper::createCsvContent($implode);
        $this->setMockCardBoard([$buyerInfo[SC::ORDER_ID]]);
        $this->uploadNg($content, CustomResponse::HTTP_CSV_VALIDATION, [
            EC::TITLE => $title,
            EC::DETAIL => $msg]);
    }

    /**
     * 商品の合計金額（割引前）を期待値から計算する。
     *
     * @param array $buyerInfo
     * @return integer
     */
    private function calcExSubtotal(array $buyerInfo):int
    {
        return $buyerInfo[SC::ORDER_PRICE] + $buyerInfo[SC::SHIPPING_PRICE];
    }

    private function verifyFileError(string $content, string $keyword, string $value = ''): void {
        $base = 'validation.file';
        $expJson = [
            EC::TITLE => __("$base.title.$keyword"),
            EC::DETAIL => __("$base.detail.$keyword", ['values' => $value])
        ];
        $this->uploadNg($content, CustomResponse::HTTP_CSV_VALIDATION, $expJson);
    }

    private function uploadNg(string $content, int $status, array $expJson = []): TestResponse {
        $response = $this->upload($content, $status);
        $this->assertJsonError($response, $status, $expJson);
        return $response;
    }

    private function uploadNgContent(string $body, int $status): TestResponse {
        $content = ShiptLogTestHelper::createCsvContent($body);
        $response = $this->upload($content, $status);
        return $response;
    }

    /**
     * エラーに関するJSON情報を検証する。
     *
     * @param TestResponse $response
     * @param integer $status
     * @param array $expJson
     * @return void
     */
    private function assertJsonError(TestResponse $response, int $status, array $expJson = []): void {
        $response->assertJson(function(AssertableJson $json) use($status, $expJson) {
            $json->hasAll([EC::TITLE, GC::STATUS, EC::REQUEST, EC::DETAIL]);
            $json->whereAll([
                EC::TITLE => $expJson[EC::TITLE],
                GC::STATUS => $status,
                EC::DETAIL => $expJson[EC::DETAIL],
                EC::REQUEST => 'api/shipping/parse',
            ]);
        });
    }

    /**
     * CSVファイルの内容で発生したエラー情報を検証する。
     *
     * @param TestResponse $response
     * @param string $msg
     * @return void
     */
    public function assertRowError(TestResponse $response,  string $msg, int $row = 2) {
        $this->assertCsvRowError($response, 'api/shipping/parse', [EC::ROW=> $row, EC::MSG => $msg]);
    }

    /**
     * CSV1行分の文字列を作成する。
     *
     * @param array $buyers
     * @return string
     */
    private function createCsvLine(array $buyers):string {
        $implode = '';
        foreach($buyers as $buyer) {
            $oneline = [
                $buyer[SC::TYPE], $buyer[SC::ORDER_ID], $buyer[SC::BUYER]];
            $oneline = ShiptLogTestHelper::padBlankToArray($oneline, 3);
            array_push($oneline, $buyer[SC::ORDER_PRICE]);
            $oneline = ShiptLogTestHelper::padBlankToArray($oneline, 1);
            array_push($oneline, $buyer[SC::SHIPPING_PRICE], $buyer[SC::DISCOUNT_AMOUNT]);
            $oneline = ShiptLogTestHelper::padBlankToArray($oneline, 6);

            $implode .= ShiptLogTestHelper::arrayToCsvString($oneline)."\n";
            if (!MtgJsonUtil::hasKey(SC::ITEMS, $buyer)) {
                continue;
                } else {
                $items = $buyer[SC::ITEMS];
                $implode .= $this->createCsvItemLine($buyer[SC::ORDER_ID], $items);
            }
        }
        return $implode;
    }

    /**
     * 商品情報のみでCSVデータを作成する。
     *
     * @param string $orderId 注文番号
     * @param array $items 商品情報配列
     * @return string
     */
    private function createCsvItemLine(string $orderId, array $items)
    {
        $implode = '';
        foreach($items as $item) {
            $itemLine = [$item[SC::TYPE], $orderId, ""];
            array_push($itemLine, $item[GC::ID], $item[SC::PRODUCT_NAME],
                        $item[StockpileHeader::QUANTITY], "", $item[SC::PRODUCT_PRICE]);
            $itemLine = ShiptLogTestHelper::padBlankToArray($itemLine, 2);
            array_push($itemLine, $item[SC::SHIPPING_METHOD], $item[SC::POSTAL_CODE], $item[SC::STATE], $item[SC::CITY],
                        $item[SC::ADDRESS_1], $item[SC::ADDRESS_2]);
            $implode .= ShiptLogTestHelper::arrayToCsvString($itemLine)."\n";
        }
        return $implode;
    }

    /**
     * Undocumented function
     *
     * @param string $content
     * @param int $status
     * @return \Illuminate\Testing\TestResponse
     */
    private function upload(string $content = '', int $status = Response::HTTP_CREATED) {
        Storage::fake('local');
        $tmpFilePath = tempnam(sys_get_temp_dir(), 'shipping_import_');
        $filename = basename($tmpFilePath).'.csv';
        try {
            // ダミーCSVファイル作成
            file_put_contents($tmpFilePath, $content);

            // 一時ファイルから UploadedFile インスタンス作成
            $file = new UploadedFile(
                $tmpFilePath, $filename, 'text/csv', null, true);
            $response = $this->uploadFile($file, $status);
            return $response;
        } finally {
            if (file_exists($tmpFilePath)) {
                unlink($tmpFilePath);
            }
        }
    }

    /**
     * UploadedFileオブジェクトを指定してアップロードテストを実行する。
     *
     * @param UploadedFile $file
     * @param int $status
     * @return \Illuminate\Testing\TestResponse
     */
    private function uploadFile(UploadedFile $file, int $status = Response::HTTP_CREATED) {
        $response = $this->postJson('/api/shipping/parse', ['file' => $file], [
            'Content-Type' => 'multipart/form-data',
        ]);
        if ($response->getStatusCode() != $status) {
            logger()->error($response->json(EC::DETAIL));
        }
        $response->assertStatus($status);
        return $response;
    }
}
