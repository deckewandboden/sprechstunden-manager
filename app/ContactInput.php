<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class ContactInput {
 public static function email(string $value): string {
  if(preg_match('/[\x00-\x1F\x7F]/',$value))throw new \InvalidArgumentException('Invalid email');
  $value=strtolower(trim($value));
  if (str_ends_with($value,'@privacy.invalid') || strlen($value)>254 || !filter_var($value,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Invalid email');
  return $value;
 }
 public static function name(string $value): string {
  if(!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x1F\x7F]/u',$value))throw new \InvalidArgumentException('Invalid name');
  $value=trim($value);
  if (preg_match('/[^\p{Z}\p{Cc}\p{Cf}]/u',$value)!==1 || mb_strlen($value)>190) throw new \InvalidArgumentException('Invalid name');
  return $value;
 }
 public static function company(string $value): string {
  if(!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x1F\x7F]/u',$value))throw new \InvalidArgumentException('Ungültiger Firmenname.');
  $value=trim($value);
  if(mb_strlen($value)>190)throw new \InvalidArgumentException('Der Firmenname darf höchstens 190 Zeichen enthalten.');
  return $value;
 }
 public static function subject(string $value): string {
  return self::name($value);
 }
 public static function body(string $value): string {
  if(!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0"))throw new \InvalidArgumentException('Invalid body');
  $value=trim($value);
  if (preg_match('/[^\p{Z}\p{Cc}\p{Cf}]/u',$value)!==1 || mb_strlen($value)>10000) throw new \InvalidArgumentException('Invalid body');
  return $value;
 }
}
