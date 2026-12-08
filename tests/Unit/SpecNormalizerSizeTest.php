<?php

namespace Tests\Unit;

use App\Services\Feeds\SpecNormalizer;
use PHPUnit\Framework\TestCase;

class SpecNormalizerSizeTest extends TestCase
{
    public function test_normalizes_malformed_feed_sizes(): void
    {
        // Дроби без слэша (epapoutsia / adidas)
        $this->assertSame('37 1/3', SpecNormalizer::normalizeClothingSize('37_13'));
        $this->assertSame('39 1/3', SpecNormalizer::normalizeClothingSize('39_13'));
        $this->assertSame('36 2/3', SpecNormalizer::normalizeClothingSize('36_23'));
        $this->assertSame('40 2/3', SpecNormalizer::normalizeClothingSize('40_23'));

        // Дроби через двойное подчёркивание (epapoutsia)
        $this->assertSame('38 1/2', SpecNormalizer::normalizeClothingSize('38_1_2'));
        $this->assertSame('39 1/3', SpecNormalizer::normalizeClothingSize('39_1_3'));

        // Половинки и дробные со слэшем
        $this->assertSame('40.5', SpecNormalizer::normalizeClothingSize('40_5'));
        $this->assertSame('38 2/3', SpecNormalizer::normalizeClothingSize('38_2/3'));

        // Двойные размеры обуви (22_23 не должен превращаться в 22 2/3)
        $this->assertSame('22-23', SpecNormalizer::normalizeClothingSize('22_23'));
        $this->assertSame('35-36', SpecNormalizer::normalizeClothingSize('35_36'));
        $this->assertSame('42-43', SpecNormalizer::normalizeClothingSize('42_43'));

        // Джинсы W/L и детские месяцы (modivo)
        $this->assertSame('30/32', SpecNormalizer::normalizeClothingSize('30_32'));
        $this->assertSame('32/34', SpecNormalizer::normalizeClothingSize('32_34'));
        $this->assertSame('6-9M', SpecNormalizer::normalizeClothingSize('6_9M'));
        $this->assertSame('3-6M', SpecNormalizer::normalizeClothingSize('3_6M'));
    }
}