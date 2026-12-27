--
-- Table structure for table `#__widgets`
--

CREATE TABLE IF NOT EXISTS `#__widgets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pair` int(11) NOT NULL,
  `title` varchar(255) DEFAULT '' NOT NULL,
  `body` text DEFAULT ('') NOT NULL,
  `created` datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
  `published_on` date NOT NULL DEFAULT '0000-00-00',
  `level` enum('low, high','mid') DEFAULT 'low, high' NOT NULL,
  `hits` tinyint(3) UNSIGNED DEFAULT 0 NOT NULL,
  `note` varchar(9) DEFAULT '' NOT NULL COMMENT 'has DEFAULT and, commas',
  `ratio` float DEFAULT 0 NOT NULL,
  `params` mediumtext DEFAULT ('') NOT NULL,
  `zone` char(3) DEFAULT '' NOT NULL,
  `tags` set('a','b') DEFAULT '' NOT NULL,
  `seen` timestamp DEFAULT '0000-00-00 00:00:00' NOT NULL,
  `open` int(11) NULL,
  `derived` int NOT NULL AS (`hits` + 1) STORED,
  `rank` int DEFAULT 0 NOT NULL,
  PRIMARY KEY (`id`, `pair`),
  KEY `idx_title` (`title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
