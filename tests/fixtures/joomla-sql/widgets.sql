--
-- Table structure for table `#__widgets`
--

CREATE TABLE IF NOT EXISTS `#__widgets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pair` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `created` datetime NOT NULL,
  `published_on` date NOT NULL DEFAULT '0000-00-00',
  `level` enum('low, high','mid') NOT NULL,
  `hits` tinyint(3) UNSIGNED NOT NULL,
  `note` varchar(9) NOT NULL COMMENT 'has DEFAULT and, commas',
  `ratio` float NOT NULL,
  `params` mediumtext NOT NULL,
  `zone` char(3) NOT NULL,
  `tags` set('a','b') NOT NULL,
  `seen` timestamp NOT NULL,
  `open` int(11) NULL,
  `derived` int NOT NULL AS (`hits` + 1) STORED,
  `rank` int NOT NULL,
  PRIMARY KEY (`id`, `pair`),
  KEY `idx_title` (`title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
