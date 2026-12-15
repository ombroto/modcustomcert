<?php
namespace core_user;
class fields {
    public static function get_sql_fullname($alias) {
        return ["CONCAT($alias.id, '')", []];
    }
}
