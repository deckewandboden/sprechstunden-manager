<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class ContactInput {
 public static function email(string $value): string {
  $value=strtolower(trim($value));
  if (strlen($value)>254 || !filter_var($value,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Invalid email');
  return $value;
 }
 public static function name(string $value): string {
  $value=trim($value);
  if ($value==='' || mb_strlen($value)>190 || preg_match('/[\x00-\x1F\x7F]/u',$value)) throw new \InvalidArgumentException('Invalid name');
  return $value;
 }
 public static function subject(string $value): string {
  return self::name($value);
 }
 public static function body(string $value): string {
  $value=trim($value);
  if ($value==='' || mb_strlen($value)>10000 || str_contains($value,"\0")) throw new \InvalidArgumentException('Invalid body');
  return $value;
 }
}
