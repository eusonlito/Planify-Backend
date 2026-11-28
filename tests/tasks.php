<?php declare(strict_types=1);

require dirname(__DIR__).'/src/autoload.php';

use App\Models\Task;
use App\Models\TaskList;
use App\Utils\Database;
use App\Utils\DatabaseLog;

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$file = tempnam(sys_get_temp_dir(), 'planify-tasks-');
$parent = getmypid();
register_shutdown_function(static function () use ($file, $parent) { if (getmypid() === $parent) unlink($file); });
$pdo = Database::connect($file);
new ReflectionProperty(Database::class, 'instance')->setValue(null, $pdo);
new ReflectionProperty(DatabaseLog::class, 'config')->setValue(null, ['enabled' => false]);

foreach (glob(dirname(__DIR__).'/migrations/*.sql') as $migration) {
    if (basename($migration) === '0010_task_title_order.sql') {
        $pdo->exec("INSERT INTO user (id,name,email,password,token) VALUES (1,'Owner','a@b','x','a');
            INSERT INTO task_list (id,name,sort,token) VALUES (1,'compra','title','a'),(2,'Viaje','custom','b'),(3,'Recientes','updated_at','c');
            INSERT INTO task_list_user (task_list_id,user_id,role) VALUES (1,1,'owner'),(2,1,'owner'),(3,1,'owner');
            INSERT INTO task (task_list_id,title,`order`) VALUES (1,'Leche',1),(1,'arroz',2),(2,'tren',11),(2,'Avión',12),(3,'otra',13)");
    }
    $pdo->exec(file_get_contents($migration));
}

check(array_column(Task::findByTaskList(1), 'title') === ['arroz', 'Leche'], 'Migration corrects alphabetical lists');
check(array_column(Task::findByTaskList(2), 'order') === [11, 12] && Task::findByTaskList(3)[0]->order === 13, 'Migration preserves other orders');
check(array_column(TaskList::findByUser(1), 'name') === ['compra', 'Recientes', 'Viaje'], 'List names ignore case');
check(array_column(Task::findByUser(1), 'title') === ['arroz', 'Avión', 'Leche', 'otra', 'tren'], 'Global tasks are alphabetical across lists');
check(array_column(Task::findWithFilters(1, ['task_list_id' => '2']), 'title') === ['tren', 'Avión'], 'A custom list retains manual order');

$task = Task::create(1, '  PIÑa  ');
$task->setCompleted(true);
$visible = Task::findByTaskList(1);
check(end($visible)->id === $task->id, 'Completed entries follow pending ones');
$again = Task::create(1, ' piÑa ');
check($again->id === $task->id && $again->title === 'PIÑa' && $again->completed_at === null, 'Re-adding reopens the same accented title');
$pdo->exec("UPDATE task SET updated_at='2001-01-01' WHERE id=".$task->id);
check(Task::create(1, 'piña')->updated_at === '2001-01-01', 'Re-adding a pending entry is a no-op');
check(count(Task::findByTaskList(1)) === 3 && Task::create(2, 'piña')->id !== $task->id, 'Titles are scoped to their list');

$custom = Task::findByTaskList(2)[0];
$custom->setCompleted(true);
$restored = Task::create(2, $custom->title);
check($restored->order === $custom->order, 'Reopening preserves the custom position');
$recent = Task::create(3, 'primera');
Task::create(3, 'segunda');
$recent->setCompleted(true);
$pdo->exec("UPDATE task SET updated_at='2001-01-01' WHERE task_list_id=3");
check(Task::create(3, 'PRIMERA')->order === 1, 'Reopened task returns to the top in last-updated lists');

if (function_exists('pcntl_fork')) {
    $children = [];
    foreach (['CAÑAS', 'cañas', 'Cañas'] as $title) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            new ReflectionProperty(Database::class, 'instance')->setValue(null, Database::connect($file));
            Task::create(1, $title);
            exit(0);
        }
        check($pid > 0, 'Fork succeeded');
        $children[] = $pid;
    }
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        check(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Concurrent add succeeded');
    }
    check($pdo->query("SELECT COUNT(*) FROM task WHERE task_list_id=1 AND casefold(title)='cañas'")->fetchColumn() === 1, 'Concurrent adds produce one task');
}
echo "Task behavioral checks passed\n";
