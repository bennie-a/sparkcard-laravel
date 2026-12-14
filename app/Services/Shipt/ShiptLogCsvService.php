<?php
namespace App\Services\Shipt;

use App\Enum\Shipt\MercariCsvType;
use App\Enum\ShiptMethod;
use App\Enum\ShopPlatform;
use App\Exceptions\api\Csv\CsvFormatException;
use App\Exceptions\api\Shipt\ShipmentOrderException;
use App\Facades\ShiptMethodServ;
use App\Http\Validator\ShiptLogCsvValidator;
use App\Services\AbstractCsvService;
use App\Services\Constant\ShiptConstant as SC;
use App\Models\Stockpile;
use App\Repositories\Api\Shipt\ShiptLogRepository;
use App\Services\Constant\StockpileHeader;
use App\Services\Notion\NotionService;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/**
 * 注文CSVの解析を行うサービスクラス
 */
class ShiptLogCsvService extends AbstractCsvService {

    public function __construct(private ShiptLogRepository $repo,
                                                        private NotionService $nService,
                                                        private ShiptLogCsvValidator $validator) {

    }

    /**
     * 注文CSVの内容を解析する。
     * @since 5.1.0
     * @param array $records CSV読み込み結果
     * @return array
    */
    public function parse(array $records) {
        $orders = collect([]);
        $csvCollect = collect($records);
        $orderIds = $csvCollect->pluck(SC::ORDER_ID)->unique();
        logger()->info('注文番号を取得', ['orderIds' => $orderIds->toArray()]);

        $orderIds->each(function($orderId, $index) use ($csvCollect, $orders) {
            try {
                $this->nService->hasNotionCard($orderId, $index);
                $orderRows = $this->findRowByOrderId($orderId, $csvCollect, MercariCsvType::ORDER);
                if ($orderRows->isEmpty()) {
                    throw new CsvFormatException('invalid-order-format', $orderId);
                }

                $orderRow = $orderRows->first();
                $orderError = $this->validator->validateOrderRow($orderRow);
                if (!empty($orderError)) {
                    $this->addError($index, $orderError);
                    return;
                }

                $productRows = $this->findRowByOrderId($orderId, $csvCollect, MercariCsvType::PRODUCT);
                if ($productRows->isEmpty()) {
                    throw new CsvFormatException('invalid-product-format', $orderId);
                }
                $productErrors = $this->validator->validateProductRows($productRows);
                if ($productErrors->isNotEmpty()) {
                    $this->addErrors($productErrors);
                    return;
                }

                $platform = ShopPlatform::determine($orderId);
                $fee = ShiptMethodServ::calcMethod($platform, $orderRow, $productRows);
                $address = $this->getAddressInfo($productRows, $fee->name);


                $shiptPrice = $orderRow[SC::SHIPPING_PRICE];
                $subtotal = $orderRow[SC::ORDER_PRICE] + $shiptPrice;

                $grandTotal = $subtotal - $orderRow[SC::DISCOUNT_AMOUNT];

                $items = collect([]);
                $productRows->each (function($item, $index) use ($items, $orderId, $fee, $productRows, $shiptPrice){
                    $stockId = (int)$item[SC::PRODUCT_ID];
                    $pcsPerSet = $this->extractPerSet($item[SC::PRODUCT_NAME]);

                    $quantity = $item[SC::QUANTITY];
                    $this->checkShipment($stockId, $pcsPerSet, $item[SC::QUANTITY], $index);
                    $productPrice = $this->calcProductPrice($item, $fee->price, count($productRows), $shiptPrice == 0);
                    $itemSubtotal = $this->calcItemSubtotal($productPrice, $quantity);

                    $isSet = $pcsPerSet > 0;
                    $rows = [
                        SC::INDEX => $index,
                        StockpileHeader::STOCK => Stockpile::find($stockId),
                        SC::PRODUCT_NAME => $item[SC::PRODUCT_NAME],
                        SC::QUANTITY => $quantity,
                        SC::PCS_PER_SET => $pcsPerSet,
                        SC::IS_REGISTERED => $this->repo->existsItem($orderId, $stockId),
                        SC::IS_SET => $isSet,
                        SC::SUBTOTAL => $itemSubtotal,
                        SC::UNIT_PRICE => $this->calcUnitPrice($productPrice, $isSet, $pcsPerSet),
                    ];
                    $items->push($rows);
                });


                $info = collect([SC::INDEX => $index, SC::PLATFORM => ShopPlatform::determine($orderId),
                                                                     SC::ORDER_ID => $orderId, SC::BUYER => $orderRow[SC::BUYER],
                                                                     SC::ITEM_SUBTOTAL => $subtotal,
                                                                     SC::FEE => $fee, SC::GRAND_TOTAL => $grandTotal,
                                                                     SC::DISCOUNT_AMOUNT => $orderRow[SC::DISCOUNT_AMOUNT],
                                                                     SC::ITEMS => $items]);
                $info = $info->merge($address);
                $orders->put($orderId, $info);
            } catch (ShipmentOrderException $e) {
                $this->addError($e->getIndex(), $e->getMsg());
                logger()->error('解析処理に失敗', ['orderId' => $orderId, 'index' => $e->getIndex(), 'error' => $e->getMsg()]);
                return;
            }
        });
        logger()->debug('注文番号ごとの購入者情報', [ $orders->values()->toArray() ]);
        return $orders->values();
    }

    private function getAddressInfo(Collection $productRows, string $shiptMethodName):array
    {
        $method = ShiptMethod::find($shiptMethodName);
        if ($method->isAnonymous()) {
            return [
                SC::ZIPCODE => '000-0000',
                SC::STATE => $method === ShiptMethod::RAKURAKU ? '匿名配送' : '直接取引',
                SC::CITY => '',
                SC::ADDRESS_1 => '',
                SC::ADDRESS_2 => ''
                ];
        }
        $address = $productRows->map(function ($item) {
                return [
                    SC::ZIPCODE => $item[SC::POSTAL_CODE],
                    SC::STATE => $item[SC::STATE],
                    SC::CITY => $item[SC::CITY],
                    SC::ADDRESS_1 => $item[SC::ADDRESS_1],
                    SC::ADDRESS_2 => $item[SC::ADDRESS_2]
                    ];
            })->unique()->first();
        return $address;
    }

    /**
     * 出荷枚数と在庫数のチェックを行う。
     *
     * @param int $stockId
     * @param int $pcsPerSet
     * @param integer $lot 個数
     * @param int $index 行番号
     * @throws ShipmentOrderException
     */
    private function checkShipment(int $stockId, int $pcsPerSet,  int $lot, int $index) {
            $shipment = $pcsPerSet == 0 ? $lot : $pcsPerSet * $lot;
            $errorKey = '';
            $stock = Stockpile::find($stockId);
            if ($stock->quantity == 0) {
                $errorKey = 'zero_quantity';
            } else if ($shipment > $stock->quantity) {
                $errorKey = 'excess-shipment';
            }
            if (!empty($errorKey)) {
                throw new ShipmentOrderException(Response::HTTP_BAD_REQUEST, $stockId, $errorKey, $index);
            }
    }

    protected function createRow(int $index, array $row) {
        return new ShiptRow($index, $row);
    }

    /**
     * 注文番号とCSVヘッダーのtypeに該当する行を取得する。
     *
     * @param string $orderId
     * @param Collection $rows
     * @param MercariCsvType $type
     * @return Collection
     */
    private function findRowByOrderId(string $orderId, Collection $rows, MercariCsvType $type):Collection {
        return $rows->where(SC::ORDER_ID, $orderId)->where(SC::TYPE, $type->value);
    }

    /**
     * 商品名からセット枚数を抽出する。
     *
     * @return int
     */
    public function extractPerSet(string $name):int {
        $perSet = 0;
        if (preg_match('/(\d+)枚\s*セット/u', $name, $matches)) {
            $perSet = (int) $matches[1];
        }
        return $perSet;
    }

    /**
     * 1商品あたりの小計を算出する。
     *
     * @param integer $productPrice
     * @param integer $quantity
     * @return integer
     */
    private function calcItemSubtotal(int $productPrice, int $quantity):int {
        return $productPrice * $quantity;
    }

    /**
     * 1商品あたりの単価を取得する。。
     *
     * @param array $item 商品情報
     * @param integer $feePrice
     * @param integer $itemCount
     * @param boolean $isFreeShipping
     * @return integer
     */
    private function calcProductPrice(array $item, int $feePrice, int $itemCount, bool $isFreeShipping) {
        $productPrice = $item[SC::PRODUCT_PRICE];
        if ($isFreeShipping) {
            $productPrice -= round($feePrice / $itemCount);
        }
        return $productPrice;
    }

    /**
     * 1枚あたりの単価を算出する。
     *
     * @param int $productPrice 商品行の"product_price"の値
     * @param bool $isSet セット販売フラグ
     * @param int $pcsPerSet セット枚数
     * @return int
     */
    private function calcUnitPrice(int $productPrice, bool $isSet, int $pcsPerSet):int {
        if ($isSet) {
            return round($productPrice / $pcsPerSet);
        }
        return $productPrice;
    }
}

