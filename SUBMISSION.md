# Сдача тестового задания

- Платформа: `test.ooobs.ru`, попытка `@vaajnur` (Айнур Валиев)
- Статус: **автопроверка пройдена** (`passed: true`)
- Запись на собеседование: https://test.ooobs.ru/interview
- Живой JSON: https://satin-empire-millions-stolen.trycloudflare.com/ (Cloudflare quick tunnel)
- Репозиторий: https://github.com/vaajnur/test.ooobs.ru

## Ответы, отправленные в форме

- Служебные контакты-ловушки: `+74951234567`, `info@bestcompany.ru`
- `unique_clients`: **9**
- `duplicates_merged`: **7**

## Итоговая статистика сервиса

```json
{
  "crm_fetched": 17,
  "erp_fetched": 11,
  "records_dropped": 5,
  "duplicates_merged": 7,
  "unique_clients": 9
}
```

`duplicates_merged` посчитан до правила о «мелочёвке», `unique_clients` — после:
клиенты с итоговой суммой `amount < 200` в `clients[]` не попадают (правка ТЗ
`minamount`).

## Стек

PHP 8.5 (backend, только curl/json) + JavaScript (дашборд `/ui`).
Токен источников — переменная окружения `AUTH_TOKEN`, в коде не хардкодится.
