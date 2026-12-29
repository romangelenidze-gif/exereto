<?php

namespace App\Services;

use App\Models\PageContent;

final class MessengerFaq
{
    /** @var array<string, array{string,string,string}> Short button, question, default answer. */
    public const TOPICS = [
        'buy' => ['შეძენა', 'როგორ შევიძინო პროდუქტი?', "მოძებნეთ პროდუქტი Exereto-ზე, შეადარეთ ფასები და აირჩიეთ შეთავაზება. შეკვეთას მაღაზიის ვებგვერდზე გააფორმებთ. ❤️\nhttps://exereto.com/ka"],
        'delivery' => ['მიწოდება', 'როგორ ხდება საქართველოში მიწოდება?', "შეარჩიეთ გადამზიდავი, დარეგისტრირდით და მიიღეთ საბერძნეთის საწყობის მისამართი და პირადი კოდი. შეკვეთისას მიუთითეთ ეს მონაცემები. შემდეგ დაადეკლარირეთ ამანათი გადამზიდავის ვებგვერდზე.\nhttps://exereto.com/ka/help#delivery-georgia"],
        'cost' => ['გადაზიდვის ფასი', 'რა ღირს ტრანსპორტირება?', "ფასი დამოკიდებულია ამანათის წონაზე, ზომებსა და გადამზიდავის ტარიფზე. შეკვეთამდე შეადარეთ პირობები.\nhttps://exereto.com/ka/help#delivery-georgia"],
        'time' => ['მიწოდების ვადა', 'რამდენ დღეში მივიღებ ამანათს?', "ვადა მოიცავს მაღაზიიდან საწყობამდე მიტანას და საქართველოში ტრანსპორტირებას. რეისების განრიგი და სავარაუდო ვადა გადაამოწმეთ თქვენს გადამზიდავთან.\nhttps://exereto.com/ka/help#delivery-georgia"],
        'payment' => ['გადახდა', 'როგორ ხდება გადახდა?', 'იხდით უშუალოდ მაღაზიის ვებგვერდზე. გადახდის ხელმისაწვდომ მეთოდებს შეკვეთის გაფორმებისას ნახავთ. 🔒 ჩატში არ გამოგზავნოთ ბარათის მონაცემები ან SMS კოდები.'],
        'original' => ['ორიგინალობა', 'პროდუქცია ორიგინალია?', 'Exereto-ზე ადარებთ ბერძნული მაღაზიების შეთავაზებებს. პროდუქტს უშუალოდ მაღაზიის ვებგვერდზე იძენთ. კონკრეტული ნივთის ნამდვილობისა და გარანტიის შესახებ ინფორმაცია გამყიდველთან გადაამოწმეთ.'],
        'customs' => ['განბაჟება', 'როგორ ხდება განბაჟება?', "შეინახეთ მაღაზიის ინვოისი და დაადეკლარირეთ ამანათი. მოქმედი ლიმიტები და შესაძლო გადასახადები წინასწარ გადაამოწმეთ გადამზიდავთან ან შემოსავლების სამსახურთან.\nhttps://exereto.com/ka/help#delivery-georgia"],
        'translate' => ['თარგმნა', 'ბერძნული არ ვიცი, როგორ შევუკვეთო?', "გახსენით მაღაზიის გვერდი Chrome-ში. მენიუში აირჩიეთ „თარგმნა“ და მიუთითეთ ქართული ენა.\nhttps://exereto.com/ka/help#translate-guide"],
        'free' => ['მომსახურების ფასი', 'Exereto-ს მომსახურება ფასიანია?', 'Exereto-ზე პროდუქტის მოძებნა და ფასების შედარება უფასოა. ნივთის საფასურს მაღაზიას უხდით. ტრანსპორტირების ღირებულება ცალკე გადაამოწმეთ.'],
        'operator' => ['ოპერატორი', 'როგორ დავუკავშირდე ოპერატორს?', "დაგვიტოვეთ შეკითხვა აქვე. შეგიძლიათ გამოგვიგზავნოთ პროდუქტის ბმული ან ფოტო. ჩვენი გუნდი შეძლებისდაგვარად მალე გიპასუხებთ. ❤️\ninfo@exereto.com"],
    ];

    public static function topic(string $text, ?string $payload): ?string
    {
        if ($payload !== null) {
            $key = substr($payload, 4);

            return str_starts_with($payload, 'faq:') && ($key === 'menu' || isset(self::TOPICS[$key])) ? $key : null;
        }
        $text = mb_strtolower(trim($text));
        if ($text === '' || mb_strlen($text) > 400 || str_contains($text, '://')) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/ოპერატორ|ადამიანთან|დაგიკავშირდ|დავუკავშირდ|оператор|human|agent/u', $text) => 'operator',
            (bool) preg_match('/განბაჟ|საბაჟ/u', $text) => 'customs',
            (bool) preg_match('/ორიგინალ|ნამდვილ/u', $text) => 'original',
            (bool) preg_match('/ბერძნულ|თარგმ/u', $text) => 'translate',
            (bool) preg_match('/საკომისიო|მომსახურება|უფასოა/u', $text) => 'free',
            (bool) preg_match('/რამდენ დღ|რამდენი დღ|ვადა|რამდენ ხან/u', $text) => 'time',
            (bool) preg_match('/მიწოდ|ტრანსპორტ|ჩამოტან|გადაზიდ|გადამზიდ|ამანათ/u', $text) => preg_match('/ღირს|ღირებ|ფას|ტარიფ/u', $text) ? 'cost' : 'delivery',
            (bool) preg_match('/გადახდ|გადავიხად|ბარათ/u', $text) => 'payment',
            (bool) preg_match('/შევიძინ|შეძენ|ვიყიდ|შევუკვეთ|შეკვეთ/u', $text) => 'buy',
            (bool) preg_match('/^(გამარჯობა|სალამი|მენიუ|დახმარება|menu|hi|hello|привет)[!?.\s]*$/u', $text) => 'menu',
            default => null,
        };
    }

    /** @return array{text:string,quick_replies?:list<array<string,string>>} */
    public static function message(string $topic): array
    {
        $menu = in_array($topic, ['menu', 'fallback'], true);
        $text = $menu ? 'გამარჯობა! 👋 მე Exereto-ს ავტომატური ასისტენტი ვარ. აირჩიეთ თემა ან მოგვწერეთ თქვენი შეკითხვა.'
            : (PageContent::where('key', 'messenger.'.$topic)->value('value') ?: self::TOPICS[$topic][2]);
        $result = ['text' => $text];
        if ($topic !== 'operator') {
            $buttons = $menu ? self::TOPICS : ['menu' => ['მენიუ'], 'operator' => self::TOPICS['operator']];
            foreach ($buttons as $key => $button) {
                $result['quick_replies'][] = ['content_type' => 'text', 'title' => $button[0], 'payload' => 'faq:'.$key];
            }
        }

        return $result;
    }
}
