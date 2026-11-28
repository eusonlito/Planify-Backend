WITH ranked AS (
    SELECT t.id, ROW_NUMBER() OVER (
        PARTITION BY t.task_list_id ORDER BY casefold(t.title), t.id
    ) AS position
    FROM task t
    JOIN task_list tl ON tl.id = t.task_list_id
    WHERE tl.sort = 'title'
)
UPDATE task SET `order` = ranked.position
FROM ranked WHERE task.id = ranked.id;
