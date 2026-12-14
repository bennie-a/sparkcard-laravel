<?php
namespace App\Enum;
/**
 * 発送方法を示すEnum
 */

use App\Models\Shipping;

/**
 * 発送方法を示したenumクラス
 */
enum ShiptMethod: string {
    case MINI = 'ミニレター';
    case CLICK = 'クリックポスト';
    case REGISTER_MAIL = '簡易書留';
    case RAKURAKU = 'らくらくメルカリ便';
    case DIRECT = '手渡し';
    case NEKOPOST = 'メルカリBiz配送';
    case YUPACKET = 'ゆうパケットポストmini';
    case TBD = '未定(出品者が手配)';
    case UNDEFINED = '不明';

    /**
     * 匿名配送かどうか検証する。
     *
     * @return boolean
     */
    public function isAnonymous()
    {
        return match($this) {
            self::RAKURAKU => true,
            self::DIRECT => true,
            default => false
        };
    }
    /**
     * 金額に応じて発送方法をDBから取得する。
     *
     * @param integer $price
     * @return Shipping
     * @deprecated 6.1.0
     */
    public static function findByPrice(int $price) {
        $method =  self::MINI;
        if ($price >= 1500 && $price < 9999) {
            $method = self::RAKURAKU;
        } else if ($price >= 10000) {
            $method = self::REGISTER_MAIL;
        }
        $method = Shipping::findByMethod($method->value);
        return $method;
    }

    public static function find(string $value) {
        return ShiptMethod::tryFrom($value) ?? ShiptMethod::UNDEFINED;
    }
}
