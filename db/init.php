<?php
session_start();
define('DB_DRIVER','sqlite');
define('DB_SQLITE_PATH', __DIR__.'/cafedb.sqlite');
function db(){ static $pdo; if($pdo) return $pdo; $pdo=new PDO('sqlite:'.DB_SQLITE_PATH); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $pdo->exec("CREATE TABLE IF NOT EXISTS categories(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,sort_order INTEGER DEFAULT 0)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS items(id INTEGER PRIMARY KEY AUTOINCREMENT,category_id INTEGER,name TEXT,price REAL,image TEXT,is_active INTEGER DEFAULT 1)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS orders(id INTEGER PRIMARY KEY AUTOINCREMENT,table_no TEXT,customer_name TEXT,phone TEXT,status TEXT DEFAULT 'pending',total REAL DEFAULT 0,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS order_items(id INTEGER PRIMARY KEY AUTOINCREMENT,order_id INTEGER,item_id INTEGER,item_name TEXT,price REAL,qty INTEGER)");
  $c=$pdo->query("SELECT COUNT(*) c FROM categories")->fetch()['c']??0; if(!$c){ $cats=['Brain Attacker','Shakes','Coffee','Burger','Pizza','Fries']; $i=1; $s=$pdo->prepare('INSERT INTO categories(name,sort_order) VALUES(?,?)'); foreach($cats as $x){$s->execute([$x,$i++]);}
    $get=$pdo->prepare('SELECT id FROM categories WHERE name=?'); $ins=$pdo->prepare('INSERT INTO items(category_id,name,price) VALUES(?,?,?)');
    foreach([['Brain Attacker','Ice Tea',79],['Shakes','Oreo Shake',90],['Coffee','Cold Coffee',49],['Burger','Veg. Burger',59]] as $r){$get->execute([$r[0]]);$cid=$get->fetch()['id'];$ins->execute([$cid,$r[1],$r[2]]);} }
  return $pdo;
}
function currency($n){return '₹'.number_format($n,2);} ?>